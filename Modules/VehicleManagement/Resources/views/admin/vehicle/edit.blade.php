@section('title', translate('edit_vehicle'))

@extends('adminmodule::layouts.master')

@push('css_or_js')
@endpush

@section('content')
    <!-- Main Content -->
    <div class="main-content">
        <div class="container-fluid">
            <div class="d-flex align-items-center gap-3 justify-content-between mb-4">
                <h2 class="fs-22 text-capitalize">{{ translate('edit_vehicle') }}</h2>
            </div>

            <form id="vehicle_form" action="{{ route('admin.vehicle.update', ['id' => $vehicle->id]) }}" enctype="multipart/form-data"
                method="POST">
                @csrf
                @method('PUT')
                <div class="row mb-3">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="text-primary text-uppercase mb-4">{{ translate('vehicle_information') }}</h5>
                                <div class="row align-items-end">
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4 text-capitalize">
                                            <label for="brand_id" class="mb-2">{{ translate('vehicle_brand') }} <span
                                                    class="text-danger">*</span></label>
                                            <select class="js-select-ajax cmn_focus" name="brand_id" id="brand_id"
                                                onchange="ajax_models('{{ url('/') }}/admin/vehicle/attribute-setup/model/ajax-models/'+this.value)"
                                                required tabindex="1">
                                                @if (isset($vehicle->brand))
                                                    <option value="{{ $vehicle->brand->id }}" selected="selected">
                                                        {{ $vehicle->brand->name }}</option>
                                                @endif
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4" id="model-selector">
                                            <label for="model_id" class="mb-2">{{ translate('vehicle_model') }}
                                                <span class="text-danger">*</span></label>
                                            <select class="theme-input-style w-100 form-control js-select"
                                                name="model_id" id="model_id"
                                                data-placeholder="{{ translate('First, select a brand') }}" required tabindex="2">
                                                @if (isset($vehicle->model))
                                                    <option value="{{ $vehicle->model->id }}" selected="selected">
                                                        {{ $vehicle->model->name }}</option>
                                                @endif
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4 text-capitalize">
                                            <label for="vehicle_category"
                                                class="mb-2">{{ translate('vehicle_category') }} <span
                                                    class="text-danger">*</span></label>
                                            <select class="js-select-ajax cmn_focus" id="vehicle_category" name="category_id"
                                                required tabindex="3">
                                                <option value="0" selected disabled>
                                                    {{ translate('select_vehicle_category') }}</option>
                                                @if (isset($vehicle->category))
                                                    <option value="{{ $vehicle->category->id }}" selected="selected">
                                                        {{ $vehicle->category->name }}</option>
                                                @endif
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4">
                                            <label for="licence_plate_num"
                                                class="mb-2">{{ translate('licence_plate_number') }} <span
                                                    class="text-danger">*</span></label>
                                            <input type="text" id="licence_plate_number" class="form-control"
                                                name="licence_plate_number" value="{{ $vehicle->licence_plate_number }}"
                                                placeholder="Ex: DB-3212 " required tabindex="4">
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4">
                                            <label for="licence_expire_date"
                                                class="mb-2">{{ translate('licence_expire_date') }} <span
                                                    class="text-danger">*</span></label>
                                            <input type="date" id="licence_expire_date" name="licence_expire_date"
                                                value="{{ $vehicle->licence_expire_date->format('Y-m-d') }}"
                                                class="form-control" required tabindex="5">
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4">
                                            <label for="vin_number" class="mb-2">{{ strtoupper(translate('vin')) }}
                                                {{ translate('number') }}
                                            </label>
                                            <input type="text" id="vin_number" class="form-control" name="vin_number"
                                                value="{{ $vehicle->vin_number }}" placeholder="Ex: 1HGBH41JXMN109186" tabindex="6">
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4">
                                            <label for="transmission" class="mb-2">{{ translate('transmission') }}
                                            </label>
                                            <input type="text" id="transmission" class="form-control"
                                                value="{{ $vehicle->transmission }}" name="transmission"
                                                placeholder="Ex: AMT" tabindex="7">
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4">
                                            <label for="parcel_weight_capacity"
                                                class="mb-2">{{ translate('parcel_weight_capacity') }}
                                                ({{businessConfig(key: 'parcel_weight_unit')?->value ?? 'kg'}})
                                            </label>
                                            <input type="number" maxlength="999999999"
                                                value="{{ $vehicle?->parcel_weight_capacity ?? '' }}"
                                                id="parcel_weight_capacity" class="form-control"
                                                name="parcel_weight_capacity" placeholder="Ex: 10" tabindex="8">
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4 text-capitalize">
                                            <label for="fuel_type" class="mb-2">{{ translate('fuel_type') }} <span
                                                    class="text-danger">*</span></label>
                                            <select class="js-select cmn_focus" id="fuel_type" name="fuel_type" required tabindex="9">
                                                @foreach(FUEL_TYPES as $key => $value)
                                                    <option value="{{$key}}" {{ $key == $vehicle->fuel_type ? 'selected' : '' }}>{{ translate($key) }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>

                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4 text-capitalize">
                                            <label for="ownership" class="mb-2">{{ translate('ownership') }} <span
                                                    class="text-danger">*</span></label>
                                            <select class="js-select cmn_focus" id="ownership" name="ownership" required tabindex="10">
                                                <option value="0" selected disabled>{{ translate('select_owner') }}
                                                </option>
                                                <option value="admin"
                                                    {{ 'admin' == $vehicle->ownership ? 'selected' : '' }}>
                                                    {{ translate('admin') }}</option>
                                                <option value="driver"
                                                    {{ 'driver' == $vehicle->ownership ? 'selected' : '' }}>
                                                    {{ translate('driver') }}</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-sm-6 col-xl-4">
                                        <div class="mb-4 text-capitalize">
                                            <label for="driver" class="mb-2">{{ translate('driver') }} <span
                                                    class="text-danger">*</span></label>
                                            <select class="js-select cmn_focus" id="driver" name="driver_id" required tabindex="11">
                                                <option value="0" selected disabled>{{ translate('select_driver') }}
                                                </option>
                                                @if (isset($vehicle->driver))
                                                    <option value="{{ $vehicle->driver->id }}" selected="selected">
                                                        {{ $vehicle->driver?->first_name }}
                                                        {{ $vehicle->driver?->last_name }}</option>
                                                @endif
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <div class="card mt-3">
                            <div class="card-body">
                                <h5 class="mb-4 text-primary text-uppercase">{{ translate('Upload Documents') }}</h5>
                                <div class="d-flex flex-wrap gap-3">
                                    <!-- Display Existing Documents -->
                                    @if (!empty($vehicle->documents))
                                        @foreach ($vehicle->documents as $document)
                                            <div class="show-image">
                                                <div class="file__value bg-transparent border border-C5D2D2 remove_outside"
                                                     data-document="{{ $document }}">
                                                    <img class="file__value--icon"
                                                         src="{{ getExtensionIcon($document) }}"
                                                         alt="">
                                                    <div class="file__value--text">{{ $document }}</div>
                                                    <div class="file__value--remove fw-bold"
                                                         data-id="{{$document}}">
                                                        <img
                                                            src="{{ dynamicAsset('public/assets/admin-module/img/icons/close-circle.svg') }}"
                                                            alt="">
                                                    </div>
                                                    <input type="hidden" name="existing_documents[]"
                                                           value="{{ $document }}" tabindex="12">
                                                </div>
                                            </div>

                                        @endforeach
                                    @endif



                                    <!-- Dynamic Container for Uploaded Files -->
                                    <div class="d-flex flex-wrap gap-3" id="selected-files-container1"></div>
                                    <div class="d-flex flex-wrap gap-3" id="input-data"></div>

                                    <!-- Upload New Documents -->
                                    <div class="upload-file file__input cmn_focus rounded-10" id="file__input">
                                        <input type="file" class="upload-file__input2" tabindex="13" accept="{{ IMAGE_ACCEPTED_EXTENSIONS }}, {{ FILE_ACCEPTED_EXTENSIONS }}" multiple/>
                                        <div class="upload-file__img2">
                                            <div
                                                class="upload-box rounded media gap-4 align-items-center px-3 py-2 bg-fcfcfc">
                                                <i class="bi bi-cloud-arrow-up-fill fs-20 opacity-50"></i>
                                                <div class="media-body">
                                                    <p class="text-muted mb-2 fs-12">Upload</p>
                                                    <h6 class="fs-12">File or image</h6>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-3 mt-3">
                    <button class="btn btn-primary cmn_focus" type="submit" tabindex="14">{{ translate('update') }}</button>
                </div>
            </form>

            {{-- The car as customers see it once the driver accepts (VehicleLooksController). --}}
            <form action="{{ route('admin.vehicle.looks', ['id' => $vehicle->id]) }}" method="post" enctype="multipart/form-data" class="card mt-4 js-car-looks"><style>.js-car-looks label,.js-car-looks label *{text-transform:none!important}</style>
                @csrf
                <div class="card-body">
                    <h5 class="mb-1">{{ translate('The car as customers see it') }}</h5>
                    <p class="fs-12 text-muted mb-3">{{ translate('Shown to the customer once this driver accepts a ride, so they find the right car. Up to 4 photos: front with the plate, side, back, inside.') }}</p>
                    <div class="row gy-3">
                        <div class="col-sm-6 col-lg-4">
                            <label for="vehicle_color" class="form-label">{{ translate('Colour') }}</label>
                            <input type="text" id="vehicle_color" name="color" maxlength="40" class="form-control"
                                   value="{{ $vehicle->color }}" placeholder="{{ translate('e.g. White') }}">
                        </div>
                        <div class="col-sm-6 col-lg-8">
                            <label for="vehicle_photos" class="form-label">{{ translate('Add photos') }}</label>
                            <input type="file" id="vehicle_photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple class="form-control">
                        </div>
                        @php($carPhotos = \Modules\VehicleManagement\Http\Controllers\Web\Admin\VehicleLooksController::urls($vehicle->photos))
                        @if($carPhotos)
                            <div class="col-12 d-flex flex-wrap gap-3">
                                @foreach(array_values(array_filter((array)$vehicle->photos)) as $i => $name)
                                    <label class="d-flex flex-column gap-1 align-items-start">
                                        <img src="{{ $carPhotos[$i] }}" alt="" style="width:140px;height:100px;object-fit:cover;border-radius:6px">
                                        <span class="fs-12"><input type="checkbox" name="remove[]" value="{{ $name }}"> {{ translate('Remove') }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <div class="d-flex justify-content-end mt-3">
                        <button class="btn btn-primary" type="submit">{{ translate('Save the car') }}</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <!-- End Main Content -->
@endsection

@push('script')
    <script src="{{ dynamicAsset('public/assets/admin-module/js/vehicle-management/vehicle/create.js') }}"></script>

    <script>
        "use strict";
        "use strict";

        function ajax_models(route) {
            $.get({
                url: route,
                dataType: 'json',
                data: {},
                beforeSend: function() {},
                success: function(response) {
                    $('#model_id').html(response.template);
                },
                complete: function() {

                },
            });
        }

        $('#brand_id').select2({
            ajax: {
                url: '{{ route('admin.vehicle.attribute-setup.brand.all-brands', parameters: ['status' => 'active']) }}',
                data: function(params) {
                    return {
                        q: params.term, // search term
                        page: params.page,
                    };
                },
                processResults: function(data) {
                    //
                    return {
                        results: data
                    };
                },
                __port: function(params, success, failure) {
                    var $request = $.ajax(params);
                    $request.then(success);
                    $request.fail(failure);
                    return $request;
                }
            }
        });

        $('#vehicle_category').select2({
            ajax: {
                url: '{{ route('admin.vehicle.attribute-setup.category.all-categories', parameters: ['status' => 'active']) }}',
                data: function(params) {
                    return {
                        q: params.term, // search term
                        page: params.page
                    };
                },
                processResults: function(data) {
                    return {
                        results: data
                    };
                },
                __port: function(params, success, failure) {
                    let $request = $.ajax(params);
                    $request.then(success);
                    $request.fail(failure);
                    return $request;
                }
            }
        });

        let all_driver = 0;

        $('.js-select-driver').select2({
            ajax: {
                url: '{{ route('admin.driver.get-all-ajax-vehicle') }}',
                data: function(params) {
                    return {
                        search: params.term, // search term
                        all_driver: all_driver,
                        page: params.page
                    };
                },
                processResults: function(data) {

                    return {
                        results: data
                    };
                },
                __port: function(params, success, failure) {
                    var $request = $.ajax(params);
                    $request.then(success);
                    $request.fail(failure);
                    return $request;
                }
            }
        });
        $('#vehicle_form').on('submit', function (event) {
            if ($('#model_id').val() === null || $('#model_id').val() === 'select_model') {
                toastr.error('{{ translate('fill_up_vehicle_model') }}')
                event.preventDefault()
            }
        })
    </script>
@endpush
