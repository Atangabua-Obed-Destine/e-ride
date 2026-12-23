<?php

namespace Modules\AuthManagement\Service;

use App\Service\BaseService;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\BusinessManagement\Repository\SettingRepositoryInterface;
use Modules\Gateways\Traits\SmsGateway;
use Modules\UserManagement\Repository\OtpVerificationRepositoryInterface;
use Modules\UserManagement\Repository\UserRepositoryInterface;

class AuthService extends BaseService implements Interfaces\AuthServiceInterface
{
    use SmsGateway;

    protected $userRepository;
    protected $otpVerificationRepository;
    protected $settingRepository;

    public function __construct(UserRepositoryInterface $userRepository, OtpVerificationRepositoryInterface $otpVerificationRepository, SettingRepositoryInterface $settingRepository)
    {
        parent::__construct($userRepository);
        $this->userRepository = $userRepository;
        $this->otpVerificationRepository = $otpVerificationRepository;
        $this->settingRepository = $settingRepository;
    }

    public function checkClientRoute($request)
    {
        $route = str_contains($request->route()?->getPrefix(), 'customer');
        if ($route) {
            $user = $this->userRepository->findOneBy(criteria: ['phone' => $request->phone_or_email, 'user_type' => CUSTOMER]);
        } else {
            $user = $this->userRepository->findOneBy(criteria: ['phone' => $request->phone_or_email, 'user_type' => DRIVER]);
        }
        return $user;
    }

    private function generateOtp($user, $otp)
    {
        $expires_at = env('APP_MODE') == 'live' ? 3 : 1000;
        $attributes = [
            'phone_or_email' => $user->phone,
            'otp' => $otp,
            'expires_at' => Carbon::now()->addMinutes($expires_at),
        ];
        $verification = $this->otpVerificationRepository->findOneBy(['phone_or_email' => $user->phone]);
        if ($verification) {
            $verification->delete();
        }
        $this->otpVerificationRepository->create(data: $attributes);
        return $otp;
    }

    public function updateLoginUser(string|int $id, array $data): ?Model
    {
        return $this->userRepository->update(id: $id, data: $data);
    }


    /**
     * Sends a code and keeps it. The code, or null when none could be sent: in live mode a
     * code nobody received must never exist (it used to be 000000, which opened any account).
     */
    public function sendOtpToClient($user, $type = null)
    {
        $digits = $type == 'trip' ? 4 : 6;
        if (env('APP_MODE') !== 'live') {
            $test = str_repeat('0', $digits);
            self::send($user->phone, $test);
            return $this->generateOtp($user, $test);
        }
        $otp = (string)random_int(10 ** ($digits - 1), 10 ** $digits - 1);
        try {
            $result = self::send($user->phone, $otp);
        } catch (\Throwable $e) {
            $result = $e->getMessage();
        }
        if ($result !== 'success') {
            // Never the code or the number in the log.
            \Illuminate\Support\Facades\Log::warning('Sign-in code not sent: ' . ($result === 'not_found' ? 'no SMS provider is on' : 'the SMS provider refused'));
            return null;
        }
        return $this->generateOtp($user, $otp);
    }

    public function isSocialLoginEnabled(string $medium): bool
    {
        $options = businessConfig(CUSTOMER . '_login_options', LOGIN_SETTINGS)?->value ?? [];
        $master = (bool)($options['social_media_login'] ?? 0);
        $selected = (bool)($options['social_login'][$medium] ?? 0);
        return $master && $selected;
    }

    public function getSocialProfile(string $medium, string $token, ?string $uniqueId): array
    {
        $client = new Client();
        if ($medium == 'google') {
            $res = $client->request('GET', 'https://www.googleapis.com/oauth2/v3/userinfo?access_token=' . $token);
            $data = json_decode($res->getBody()->getContents(), true);
            return ['email' => $data['email'] ?? null, 'name' => $data['name'] ?? ''];
        }
        if ($medium == 'facebook') {
            $res = $client->request('GET', 'https://graph.facebook.com/' . $uniqueId . '?access_token=' . $token . '&fields=name,email');
            $data = json_decode($res->getBody()->getContents(), true);
            return ['email' => $data['email'] ?? null, 'name' => $data['name'] ?? ''];
        }
        return $this->getAppleProfile($uniqueId);
    }

    public function revokeSocialToken(?string $refreshToken): void
    {
        if (!$refreshToken) {
            return;
        }
        try {
            $apple = $this->appleLoginConfig();
            if (empty($apple['service_file'])) {
                return;
            }
            Http::asForm()->post('https://appleid.apple.com/auth/revoke', [
                'client_id' => $apple['bundle_id'] ?? '',
                'client_secret' => $this->appleClientSecret($apple),
                'token' => $refreshToken,
                'token_type_hint' => 'refresh_token',
            ]);
        } catch (\Throwable $exception) {
        }
    }

    private function appleLoginConfig(): array
    {
        return businessConfig('apple_login', SOCIAL_LOGIN)?->value ?? [];
    }

    private function appleClientSecret(array $apple): string
    {
        $keyContent = Storage::disk('public')->get('social-login/' . ($apple['service_file'] ?? ''));
        return JWT::encode([
            'iss' => $apple['team_id'] ?? '',
            'iat' => time(),
            'exp' => time() + 3600,
            'aud' => 'https://appleid.apple.com',
            'sub' => $apple['bundle_id'] ?? '',
        ], $keyContent, 'ES256', $apple['client_secret'] ?? null);
    }

    private function getAppleProfile(string $authorizationCode): array
    {
        $apple = $this->appleLoginConfig();
        $clientSecret = $this->appleClientSecret($apple);

        $response = Http::asForm()->post('https://appleid.apple.com/auth/token', [
            'grant_type' => 'authorization_code',
            'code' => $authorizationCode,
            'client_id' => $apple['bundle_id'] ?? '',
            'client_secret' => $clientSecret,
        ]);

        $idToken = $response['id_token'] ?? null;
        if (!$idToken) {
            throw new \Exception('Apple token exchange failed');
        }

        $payload = json_decode(JWT::urlsafeB64Decode(explode('.', $idToken)[1] ?? ''), true) ?? [];
        return [
            'email' => $payload['email'] ?? null,
            'name' => '',
            'refresh_token' => $response['refresh_token'] ?? null,
        ];
    }
}
