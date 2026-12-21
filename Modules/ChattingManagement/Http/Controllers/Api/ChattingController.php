<?php

namespace Modules\ChattingManagement\Http\Controllers\Api;

use App\Events\RideChatSignalEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\BusinessManagement\Service\Interfaces\QuestionAnswerServiceInterface;
use Modules\ChattingManagement\Http\Requests\StoreSendMessageRequest;
use Modules\ChattingManagement\Service\Interfaces\ChannelConversationServiceInterface;
use Modules\ChattingManagement\Service\Interfaces\ChannelListServiceInterface;
use Modules\ChattingManagement\Service\Interfaces\ChannelUserServiceInterface;
use Modules\ChattingManagement\Transformers\ChannelConversationResource;
use Modules\ChattingManagement\Transformers\ChannelListResource;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\UserManagement\Service\UserService;

class ChattingController extends Controller
{
    protected $channelConversationService;
    protected $channelListService;
    protected $channelUserService;
    protected $tripRequestService;
    protected $userService;

    protected $questionAnswerService;

    public function __construct(ChannelConversationServiceInterface $channelConversationService, ChannelListServiceInterface $channelListService,
                                ChannelUserServiceInterface         $channelUserService, TripRequestServiceInterface $tripRequestService, UserService $userService,
                                QuestionAnswerServiceInterface      $questionAnswerService
    )
    {
        $this->channelConversationService = $channelConversationService;
        $this->channelListService = $channelListService;
        $this->channelUserService = $channelUserService;
        $this->tripRequestService = $tripRequestService;
        $this->userService = $userService;
        $this->questionAnswerService = $questionAnswerService;
    }

    public function findChannel(Request $request)
    {
        $channel = $this->channelListService->findOne($request['channel_id']);
        $trip = $this->tripRequestService->findOne($channel->channelable->id);
        return response()->json(responseFormatter(DEFAULT_200, $trip?->current_status), 200);
    }


    public function channelList(Request $request): JsonResponse
    {
        $criteria = ['channelable_type' => TripRequest::class];
        $relation = [
            'channel_users.user', 'channel_conversations', 'last_channel_conversations.conversation_files',
        ];
        $whereHasRelation = [
            'channel_conversations' => [],
            'last_channel_conversations' => [],
            'channel_users' => [['user_id', '=', $request->user()->id]],
        ];
        $chatList = $this->channelListService->getBy(criteria: $criteria, whereHasRelations: $whereHasRelation, relations: $relation, orderBy: ['updated_at' => 'DESC'], limit: $request['limit'], offset: $request['offset']);
        $chatList = ChannelListResource::collection($chatList);
        return response()->json(responseFormatter(DEFAULT_200, $chatList, $request['limit'], $request['offset']));
    }

    public function createChannel(Request $request): JsonResponse
    {
        $channelIds = $this->channelUserService->getBy(criteria: ['user_id' => $request->user()->id]);
        $channelIds = $channelIds->pluck('channel_id')->toArray();

        $whereInCriteria = [
            'channel_id' => $channelIds
        ];
        $criteria = [
            'user_id' => $request['to']
        ];
        $user = $this->userService->findOne(id: $request['to']);
        $channelUser = $this->channelUserService->findOneBy(criteria: $criteria, whereInCriteria: $whereInCriteria);
        if ($channelUser) {
            $findChannel = $this->channelListService->findOne($channelUser?->channel_id);
            if ($findChannel) {
                $request->merge(['channelable_id' => $request['trip_id']]);
                $findChannel = $this->channelListService->update(id: $findChannel?->id, data: $request->all());
                return response()->json(responseFormatter(DEFAULT_200, ['user' => $user, 'channel' => ChannelListResource::make($findChannel)]), 200);
            }
        }
        $channel = $this->channelListService->createChannelWithChannelUser($request->all());
        return response()->json(responseFormatter(DEFAULT_STORE_200, ['user' => $user, 'channel' => ChannelListResource::make($channel)]), 200);
    }


    public function sendMessage(StoreSendMessageRequest $request): JsonResponse
    {
        $column = $request->user()->user_type == 'driver' ? 'driver_id' : 'customer_id';
        $trip = $this->tripRequestService->findOneBy(
            criteria: [$column => auth()->user()->id],
            whereInCriteria: ['current_status' => [ONGOING, OUT_FOR_PICKUP, ACCEPTED]],
            relations: ['customer', 'driver']
        );
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($request->has('voice_message') && !$this->channelConversationService->isVoiceMessageEnabled()) {
            return response()->json(responseFormatter(constant: VOICE_MESSAGE_DISABLED_403), 403);
        }

        // The same text sent again within seconds (a retry after the phone lost the
        // network, the first one did arrive): shown once, not twice.
        if (!$request->has('files') && !$request->has('voice_message') && filled($request['message'])
            && \Modules\ChattingManagement\Entities\ChannelConversation::where('channel_id', $request['channel_id'])
                ->where('user_id', auth()->id())->where('message', $request['message'])
                ->where('created_at', '>=', now()->subSeconds(10))->exists()) {
            return response()->json(responseFormatter(DEFAULT_STORE_200), 200);
        }

        $this->channelConversationService->sendRideMessage($trip, auth()->user(), [
            'channel_id' => $request['channel_id'],
            'message' => $request['message'],
            'trip_id' => $request['trip_id'],
            'files' => $request->has('files') ? $request->file('files') : null,
            'voice_message' => $request->has('voice_message') ? $request->file('voice_message') : null,
        ]);

        return response()->json(responseFormatter(DEFAULT_STORE_200), 200);
    }


    public function conversation(Request $request): JsonResponse
    {

        $user = auth()->user();
        $channelUser = $this->channelUserService->findOneBy(criteria: ['channel_id' => $request['channel_id'], ['user_id', '!=', $user->id]]);
        $channelUserData = [
            'is_read' => true,
        ];
        $this->channelUserService->updatedBy(criteria: ['channel_id' => $request['channel_id'], 'user_id' => $user->id], data: $channelUserData);
        $attributes = [
            'channel_id' => $request['channel_id'],
        ];
        $whereHasRelations = [
            'channel.channel_users' => ['user_id' => $user->id]
        ];
        if ($channelUser) {
            // Marks the other party's messages read and sends them a read receipt.
            $this->channelConversationService->markChannelRead((string)$request['channel_id'], $user);
        }
        $conversations = $this->channelConversationService->getBy(
            criteria: $attributes,
            whereHasRelations: $whereHasRelations,
            relations: ['user', 'conversation_files'],
            orderBy: ['id' => 'desc'],
            limit: $request['limit'],
            offset: $request['offset']
        );
        $conversations = ChannelConversationResource::collection($conversations);
        return response()->json(responseFormatter(constant: DEFAULT_200, content: $conversations, limit: $request['limit'], offset: $request['offset']));
    }

    /**
     * Marks a ride chat as read (used while the chat is open and a new message
     * arrives over the websocket). Sends a read receipt to the other party.
     */
    public function markRead(Request $request): JsonResponse
    {
        $request->validate(['channel_id' => 'required|string']);
        $marked = $this->channelConversationService->markChannelRead((string)$request['channel_id'], $request->user());
        return response()->json(responseFormatter(DEFAULT_200, ['marked' => $marked]));
    }

    /**
     * "Typing" signal for a ride chat. Not stored; the app throttles it.
     */
    public function typing(Request $request): JsonResponse
    {
        $request->validate(['channel_id' => 'required|string']);
        $sent = $this->channelConversationService->sendRideChatSignal((string)$request['channel_id'], $request->user(), RideChatSignalEvent::TYPING, [
            'typing' => $request->boolean('typing', true),
        ]);
        return response()->json(responseFormatter(DEFAULT_200, ['sent' => $sent]));
    }

    /**
     * Unread ride-chat messages for the signed-in user, for badges.
     */
    public function unreadSummary(Request $request): JsonResponse
    {
        return response()->json(responseFormatter(DEFAULT_200, $this->channelConversationService->unreadSummary($request->user())));
    }

    public function createOrFindChannel(Request $request): JsonResponse
    {
        $channelIds = $this->channelUserService->getBy(criteria: ['user_id' => $request->user()->id]);

        return response()->json();
    }

    public function createChannelWithAdmin(Request $request): JsonResponse
    {
        $channelIds = $this->channelUserService->getBy(criteria: ['user_id' => $request->user()->id]);
        $channelIds = $channelIds->pluck('channel_id')->toArray();

        $whereInCriteria = [
            'channel_id' => $channelIds
        ];
        $superAdmin = $this->userService->findOneBy(criteria: [
            'user_type' => 'super-admin'
        ]);
        $criteria = [
            'user_id' => $superAdmin->id
        ];

        $channelUser = $this->channelUserService->findOneBy(criteria: $criteria, whereInCriteria: $whereInCriteria);

        if ($channelUser) {
            $findChannel = $this->channelListService->findOne($channelUser?->channel_id);
            if ($findChannel) {
                $findChannel = $this->channelListService->update(id: $findChannel?->id, data: $request->all());
                return response()->json(responseFormatter(DEFAULT_200, ['user' => $superAdmin, 'channel' => ChannelListResource::make($findChannel)]), 200);
            }
        }
        $channel = $this->channelListService->createChannelWithAdmin(data: ['to' => $superAdmin->id]);
        return response()->json(responseFormatter(DEFAULT_STORE_200, ['user' => $superAdmin, 'channel' => ChannelListResource::make($channel)]), 200);
    }

    public function sendMessageToAdminFromDriver(StoreSendMessageRequest $request): JsonResponse
    {
        $user = auth()->user();
        $channel = $this->channelListService->findOneBy(criteria: ['id' => $request['channel_id']]);

        if (!$channel) {
            return response()->json(responseFormatter(constant: CHANNEL_NOT_FOUND_404), 403);
        }

        $channelUser = $this->channelUserService->findOneBy(criteria: ['channel_id' => $request['channel_id'], 'user_id' => $user->id]);

        if (!$channelUser) {
            return response()->json(responseFormatter(constant: CHANNEL_NOT_FOUND_404), 403);
        }

        $this->channelConversationService->sendAdminMessage($user, [
            'channel_id' => $request['channel_id'],
            'message' => $request['message'],
            'files' => $request->has('files') ? $request->file('files') : null,
        ]);

        return response()->json(responseFormatter(DEFAULT_STORE_200), 200);
    }

    public function sendPredefinedQuestionToAdminFromDriver(Request $request): JsonResponse
    {
        $user = auth()->user();
        $channel = $this->channelListService->findOneBy(criteria: ['id' => $request['channel_id']]);

        if (!$channel) {
            return response()->json(responseFormatter(constant: CHANNEL_NOT_FOUND_404), 403);
        }

        $channelUser = $this->channelUserService->findOneBy(criteria: ['channel_id' => $request['channel_id'], 'user_id' => $user->id]);

        if (!$channelUser) {
            return response()->json(responseFormatter(constant: CHANNEL_NOT_FOUND_404), 403);
        }
        $channelUserAnother = $this->channelUserService->findOneBy(criteria: ['channel_id' => $request['channel_id'], ['user_id', '!=', $user->id]]);

        $channelUserData = [
            'is_read' => true,
        ];
        $this->channelUserService->updatedBy(criteria: ['channel_id' => $request['channel_id'], ['user_id', '=', $user->id]], data: $channelUserData);
        $questionAnswer = $this->questionAnswerService->findOneBy(criteria: ['id' => $request->question_id]);

        $attributes = [
            'channel_id' => $request['channel_id'],
            'message' => $questionAnswer?->question,
            'user_id' => $user->id,
            'is_read' => 1,
        ];
        $channelConversation = $this->channelConversationService->create($attributes);
        if ($channelConversation) {
            $attributes1 = [
                'channel_id' => $request['channel_id'],
                'message' => $questionAnswer?->answer,
                'user_id' => $channelUserAnother?->user_id,
                'is_read' => 1,
            ];
            $this->channelConversationService->create($attributes1);
        }
        return response()->json(responseFormatter(DEFAULT_STORE_200), 200);
    }

}
