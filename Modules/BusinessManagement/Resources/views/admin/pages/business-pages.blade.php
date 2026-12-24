@extends('adminmodule::layouts.master')

@section('title', translate($type ?? 'about_us'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset('public/assets/admin-module/plugins/summernote/summernote-lite.min.css') }}"/>
@endpush

@section('content')

    <!-- Main Content -->
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-4">{{ translate('Business_Pages') }}</h2>

            <form action="{{ route('admin.business.pages-media.business-page.update') }}" id="business_pages_form"
                  method="post" enctype="multipart/form-data">
                @csrf
                @php
                    $maxSize = readableUploadMaxFileSize('image');
                @endphp
                <div class="mb-3">
                    <ul class="nav d-inline-flex nav--tabs p-1 rounded bg-white">
                        <li class="nav-item">
                            <a href="{{ url()->current() }}?type=about_us"
                               class="nav-link text-capitalize {{ $type == 'about_us' ? 'active' : '' }}">{{ translate('about_us') }}</a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ url()->current() }}?type=privacy_policy"
                               class="nav-link text-capitalize {{ $type == 'privacy_policy' ? 'active' : '' }}">{{ translate('privacy_policy') }}</a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ url()->current() }}?type=terms_and_conditions"
                               class="nav-link text-capitalize {{ $type == 'terms_and_conditions' ? 'active' : '' }}">{{ translate('terms_and_conditions') }}</a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ url()->current() }}?type=refund_policy"
                               class="nav-link text-capitalize {{ $type == 'refund_policy' ? 'active' : '' }}">{{ translate('refund_policy') }}</a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ url()->current() }}?type=legal"
                               class="nav-link text-capitalize {{ $type == 'legal' ? 'active' : '' }}">{{ translate('legal') }}</a>
                        </li>
                    </ul>
                </div>

                @php($icons = ['about_us' => 'bi-file-person-fill', 'privacy_policy' => 'bi-shield-fill', 'terms_and_conditions' => 'bi-clipboard-minus-fill', 'legal' => 'bi-sign-stop-fill'])
                @php($address = array_search($type, \App\Http\Controllers\LegalPageController::PAGES, true) ?: null)
                @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
                <div class="card mb-3">
                    <div class="card-body d-flex flex-wrap gap-3 align-items-center justify-content-between">
                        <div>
                            @if($draft)
                                <span class="badge bg-warning text-dark">{{ translate('Draft') }}</span>
                                <b>{{ translate('You are writing the next text. Only the team sees it.') }}</b>
                            @elseif($live)
                                <span class="badge bg-success">{{ translate('Published') }}</span>
                                <b>{{ translate('People read this text now.') }}</b>
                            @else
                                <span class="badge bg-secondary">{{ translate('Not published') }}</span>
                                <b>{{ translate('Nobody can read this page yet.') }}</b>
                            @endif
                            <div class="fs-12 text-muted mt-1">
                                @if(!empty($live['published_at'])){{ translate(key: 'Published on {date}', replace: ['date' => \Carbon\Carbon::parse($live['published_at'])->format('d M Y H:i')]) }}@endif
                                @if(\Modules\BusinessManagement\Lib\PolicyPages::untilThen($live ?? [])) {{ translate(key: 'It applies from {date}; people can still read the one before.', replace: ['date' => \Carbon\Carbon::parse($live['applies_on'])->format('d M Y')]) }}@endif
                                @if($type === 'terms_and_conditions' && !$live) {{ translate('Once the terms are published, everyone is asked to agree to them: new people when they sign up, the others the next time they open the app.') }}@endif
                            </div>
                            @if($marks)
                                <div class="fs-12 mt-2"><i class="bi bi-exclamation-triangle-fill text-warning"></i>
                                    {{ translate(key: '{n} parts are still marked in yellow: the page cannot be published before they are filled in and the mark is taken away.', replace: ['n' => count($marks)]) }}
                                    <span class="text-muted">{{ collect($marks)->unique()->take(4)->map(fn($m) => '"' . \Illuminate\Support\Str::limit($m, 50) . '"')->implode(', ') }}</span></div>
                            @endif
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            @if($address && $live)<a class="btn btn-outline-primary" target="_blank" href="{{ url($address) }}">{{ translate('See the page') }}</a>@endif
                            @if($address && $draft)<a class="btn btn-outline-primary" target="_blank" href="{{ url($address) }}?draft=1">{{ translate('See the draft as a page') }}</a>@endif
                            @if($draft)<button type="submit" form="drop_draft_form" class="btn btn-outline-danger">{{ translate('Delete the draft') }}</button>@endif
                        </div>
                    </div>
                </div>
                <div class="card mb-3">
                    <div class="card-header">
                        <h5 class="fw-medium d-flex align-items-center gap-2 text-capitalize">
                            <i
                                class="bi {{ array_key_exists($type, $icons) ? $icons[$type] : 'bi-file-person-fill' }}"></i>
                            <strong>{{ translate($type) }}
                                {{ translate('page') }}</strong>
                        </h5>
                    </div>
                    <input type="hidden" name="type" value="{{ $type ?? 'about_us' }}">
                    <div class="card-body">
                        <div class="row mb-5 mb-lg-4">
                            <div class="col-lg-6">

                                <div class="mb-4">
                                    <label for="business_address"
                                           class="mb-2">{{ translate('short_description') }}</label>
                                    <div class="character-count">
                                        <textarea name="short_description" id="business_address" cols="30" rows="5"
                                                  class="form-control character-count-field"  maxlength="800" data-max-character="800"
                                                  placeholder="{{ translate('Type Here ...') }}">{{ $data?->value['short_description'] }}</textarea>
                                        <span>{{translate('0/800')}}</span>
                                    </div>

                                </div>
                            </div>
                            <div class="col-lg-6">
                                <div class="d-flex flex-column align-items-center gap-3">
                                    <h5 class="text-capitalize">{{ translate('page_banner') }}</h5>

                                    <div class="d-flex flex-column align-items-center gap-3">
                                        <div class="upload-file">

                                            <input type="file" name="image" class="upload-file__input {{$data?->value['image'] ? "d-none":""}}" accept="{{ IMAGE_ACCEPTED_EXTENSIONS }}" data-max-upload-size="{{ $maxSize }}">
                                            <span class="edit-btn {{$data?->value['image'] ? "":"d-none"}}">
                                                <i class="bi bi-pencil-square text-primary"></i>
                                            </span>
                                            <div class="upload-file__img border-light-mode rounded-10 upload-file__img_banner">
                                                <img src="{{ onErrorImage(
                                                    $data?->value['image'],
                                                    dynamicStorage('storage/app/public/business/pages') . '/' . $data?->value['image'],
                                                    dynamicAsset('public/assets/admin-module/img/media/banner-upload-file.png'),
                                                    'business/pages/',
                                                ) }}"
                                                     alt="">
                                            </div>
                                        </div>
                                        <p class="opacity-75 max-w220 mx-auto">
                                            {{ translate(key: 'File Format - {format}, Image Size - Maximum {imageSize}, Image Ratio - {ratio}', replace: ['format' => IMAGE_ACCEPTED_EXTENSIONS, 'imageSize' => $maxSize, 'ratio' => '3:1']) }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <h5 class="mb-2 text-capitalize">{{ translate('long_description') }}</h5>
                        <textarea id="summernote"
                                  name="long_description">{{ $data?->value['long_description'] }}</textarea>

                        <h5 class="mb-2 mt-4">{{ translate('In French') }}</h5>
                        <p class="fs-12 text-muted">{{ translate('Shown to people who use E-Ride in French. Left empty, they read the text above.') }}</p>
                        <textarea name="short_description_fr" rows="3" maxlength="800" class="form-control mb-3" placeholder="{{ translate('short_description') }}">{{ $data?->value['short_description_fr'] ?? '' }}</textarea>
                        <textarea id="summernote-fr"
                                  name="long_description_fr">{{ $data?->value['long_description_fr'] ?? '' }}</textarea>
                        @if($live && in_array($type, ['privacy_policy', 'terms_and_conditions', 'refund_policy']))
                            <div class="mt-4" style="max-width:360px">
                                <label class="mb-2" for="applies_on">{{ translate('The new text applies from') }}</label>
                                <input type="date" class="form-control" id="applies_on" name="applies_on" min="{{ now()->toDateString() }}" max="{{ now()->addYear()->toDateString() }}" value="{{ old('applies_on', now()->addDays(15)->toDateString()) }}">
                                <p class="fs-12 text-muted mt-1 mb-0">{{ translate('People are told at once. Until that day they can still read the text that applies now. The terms promise at least 15 days.') }}</p>
                            </div>
                        @endif
                        <div class="col-12 d-flex flex-wrap justify-content-end gap-3 mt-5">
                            <button type="submit" name="do" value="draft"
                                    class="btn btn-outline-primary cmn_focus">{{ translate('Save as a draft') }}</button>
                            <button type="submit" name="do" value="publish" id="publish_button"
                                    class="btn btn-primary cmn_focus">{{ translate('Publish') }}</button>
                        </div>
                    </div>
                </div>
            </form>
            <form id="drop_draft_form" method="post" action="{{ route('admin.business.pages-media.business-page.drop-draft') }}"
                  onsubmit="return confirm('{{ translate('Delete the draft for good') }}?')">@csrf @method('DELETE')
                <input type="hidden" name="type" value="{{ $type }}"></form>
        </div>
    </div>
    <!-- End Main Content -->

@endsection

@push('script')
    <script src="{{ dynamicAsset('public/assets/admin-module/plugins/summernote/summernote-lite.min.js') }}"></script>

    <script>
        "use strict";

        let permission = false;
        @can('business_edit')
            permission = true;
        @endcan

        $('#business_pages_form').on('submit', function (e) {
            if (!permission) {
                toastr.error('{{ translate('you_do_not_have_enough_permission_to_update_this_settings') }}');
                e.preventDefault();
                return;
            }
            @if(in_array($type, ['privacy_policy', 'terms_and_conditions', 'legal']))
            // Everyone gets a message when one of these is published.
            if (e.originalEvent && e.originalEvent.submitter && e.originalEvent.submitter.id === 'publish_button'
                && !confirm('{{ translate('Publish now? Everyone gets a message that this page has changed.') }}')) {
                e.preventDefault();
            }
            @endif
        });
        $(document).ready(function () {
            // Yellow marks are what is still to fill in: this button takes them away from the chosen text, or puts one.
            const yellowMark = function (context) {
                return $.summernote.ui.button({
                    contents: '<span style="background:#FFE58A;color:#141416;padding:0 5px">{{ translate('To check') }}</span>',
                    tooltip: '{{ translate('Mark in yellow, or take the mark away') }}',
                    click: function () {
                        const s = window.getSelection();
                        if (!s.rangeCount) return;
                        const at = s.getRangeAt(0).startContainer;
                        const mark = (at.nodeType === 1 ? at : at.parentElement).closest('mark');
                        context.invoke('editor.beforeCommand');
                        if (mark) {
                            $(mark).contents().unwrap();
                        } else if (!s.isCollapsed) {
                            const range = s.getRangeAt(0), m = document.createElement('mark');
                            m.appendChild(range.extractContents());
                            range.insertNode(m);
                        }
                        context.invoke('editor.afterCommand');
                    }
                }).render();
            };
            $('#summernote, #summernote-fr').summernote({
                buttons: {yellowMark: yellowMark},
                placeholder: '{{ translate('describe_about_this_page') }}',
                tabsize: 2,
                height: 420,
                toolbar: [
                    ['style', ['style']],
                    ['font', ['bold', 'underline', 'clear']],
                    ['color', ['color']],
                    ['mark', ['yellowMark']],
                    ['para', ['ul', 'ol', 'paragraph']],
                    ['table', ['table']],
                    ['insert', ['link', 'picture', 'video']],
                    ['view', ['fullscreen', 'codeview', 'help']]
                ]
            });
        });
    </script>
@endpush
