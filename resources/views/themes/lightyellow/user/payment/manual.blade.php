@extends(template().'layouts.user')

@section('title')
    {{ __('Pay with :gateway', ['gateway' => optional($deposit->gateway)->name ?? '']) }}
@endsection

@section('content')
    <section class="feature-section">
        <div class="container">
            <div class="row justify-content-center">
                <div class="feature-box">
                    <div class="col-md-12">
                        <!-- Header Section -->
                        <div class="payment-header text-center mb-4">
                            <h1 class="title h3 mb-3">{{ __('Payment Instructions') }}</h1>
                            
                            <!-- Payment Summary -->
                            <div class="payment-summary card border-0 bg-light mb-4">
                                <div class="card-body py-3">
                                    <p class="mb-2">
                                        {{ __('You have requested to pay') }} 
                                        <strong class="text--base">
                                            {{ getAmount($deposit->amount) }} {{ $deposit->payment_method_currency }}
                                        </strong>
                                    </p>
                                    <p class="mb-0">
                                        {{ __('Please pay exactly') }}
                                        <strong class="text--base">
                                            {{ getAmount($deposit->payable_amount) }} {{ $deposit->payment_method_currency }}
                                        </strong>
                                        {{ __('for successful payment') }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Gateway Instructions -->
                        @if(optional($deposit->gateway)->note)
                            <div class="gateway-note alert alert-info mb-4">
                                <div class="d-flex align-items-start">
                                    <i class="fas fa-info-circle me-2 mt-1"></i>
                                    <div>{!! $deposit->gateway->note !!}</div>
                                </div>
                            </div>
                        @endif

                        <!-- Payment Form -->
                        <form action="{{ route('addFund.fromSubmit', $deposit->trx_id) }}" method="post" 
                              enctype="multipart/form-data" class="preview-form" id="paymentForm">
                            @csrf

                            @if(optional($deposit->gateway)->parameters)
                                <div class="payment-fields">
                                    @foreach($deposit->gateway->parameters as $k => $v)
                                        <div class="form-field mb-3">
                                            @if($v->type == "text" || $v->type == "number")
                                                <!-- Text & Number Fields -->
                                                <label for="field-{{ $k }}" class="form-label">
                                                    {{ __($v->field_label) }}
                                                    @if($v->validation == 'required')
                                                        <span class="text-danger">*</span>
                                                    @endif
                                                </label>
                                                <input type="{{ $v->type }}" 
                                                       name="{{ $k }}" 
                                                       id="field-{{ $k }}"
                                                       class="form-control bg-transparent"
                                                       value="{{ old($k) }}"
                                                       @if($v->validation == "required") required @endif
                                                       @if($v->type == "number") inputmode="numeric" @endif>
                                                
                                                @error($k)
                                                    <div class="invalid-feedback d-block">
                                                        {{ trans($message) }}
                                                    </div>
                                                @enderror

                                            @elseif($v->type == "textarea")
                                                <!-- Textarea Field -->
                                                <label for="field-{{ $k }}" class="form-label">
                                                    {{ __($v->field_label) }}
                                                    @if($v->validation == 'required')
                                                        <span class="text-danger">*</span>
                                                    @endif
                                                </label>
                                                <textarea name="{{ $k }}" 
                                                          id="field-{{ $k }}"
                                                          class="form-control bg-transparent"
                                                          rows="4"
                                                          @if($v->validation == "required") required @endif>{{ old($k) }}</textarea>
                                                
                                                @error($k)
                                                    <div class="invalid-feedback d-block">
                                                        {{ trans($message) }}
                                                    </div>
                                                @enderror

                                            @elseif($v->type == "file")
                                                <!-- File Upload Field -->
                                                <label class="form-label">
                                                    {{ __($v->field_label) }}
                                                    @if($v->validation == 'required')
                                                        <span class="text-danger">*</span>
                                                    @endif
                                                </label>
                                                
                                                <div class="file-upload-wrapper">
                                                    <div class="image-upload-card card">
                                                        <div class="card-body text-center p-3">
                                                            <div class="image-preview-container mb-2">
                                                                <img id="preview-{{ $k }}" 
                                                                     class="preview-image img-fluid rounded border"
                                                                     src="{{ getFile(config('filelocation.default')) }}"
                                                                     alt="{{ __('Upload preview') }}">
                                                            </div>
                                                            
                                                            <label for="file-{{ $k }}" class="btn btn-outline-primary btn-sm cursor-pointer">
                                                                <i class="fas fa-cloud-upload-alt me-1"></i>
                                                                {{ __('Choose File') }}
                                                            </label>
                                                            
                                                            <input type="file" 
                                                                   name="{{ $k }}" 
                                                                   id="file-{{ $k }}" 
                                                                   class="d-none" 
                                                                   accept="image/*"
                                                                   @if($v->validation == "required") required @endif>
                                                            
                                                            <div class="form-text mt-1 small">
                                                                {{ __('Supported: JPG, PNG, GIF') }}
                                                            </div>
                                                        </div>
                                                    </div>
                                                    
                                                    @error($k)
                                                        <div class="invalid-feedback d-block">
                                                            {{ trans($message) }}
                                                        </div>
                                                    @enderror
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            <!-- Submit Button -->
                            <div class="form-submit mt-4">
                                <button type="submit" class="btn cmn-btn w-100 py-3" id="submitBtn">
                                    <span class="submit-text">{{ __('Confirm Payment') }}</span>
                                    <div class="spinner-border spinner-border-sm d-none" role="status">
                                        <span class="visually-hidden">{{ __('Loading...') }}</span>
                                    </div>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

@push('style')
<style>
    .payment-summary {
        border-left: 4px solid var(--base-color);
    }

    .image-upload-card {
        transition: all 0.3s ease;
        border: 2px dashed #dee2e6;
        max-width: 300px;
        margin: 0 auto;
    }

    .image-upload-card:hover {
        border-color: var(--base-color);
    }

    .preview-image {
        max-height: 140px;
        width: auto;
        object-fit: contain;
    }

    .cursor-pointer {
        cursor: pointer;
    }

    .gateway-note {
        background: #f8f9fa;
        border-left: 4px solid #17a2b8;
    }

    /* ✅ Responsive adjustments for mobile */
    @media (max-width: 576px) {
        .image-upload-card {
            padding: 10px !important;
            max-width: 90%;
        }

        .preview-image {
            max-height: 100px;
        }

        .btn.btn-outline-primary.btn-sm {
            font-size: 13px;
            padding: 6px 12px;
        }

        .card-body.p-3 {
            padding: 0.75rem !important;
        }

        #submitBtn {
            font-size: 15px;
            padding: 12px;
        }
    }
</style>
@endpush

@push('script')
<script>
    'use strict';
    
    document.addEventListener('DOMContentLoaded', function() {
        // File upload preview functionality
        document.querySelectorAll('input[type="file"]').forEach(function(input) {
            input.addEventListener('change', function(e) {
                const file = e.target.files[0];
                const previewId = 'preview-' + this.name;
                const preview = document.getElementById(previewId);
                
                if (file && preview) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        preview.src = e.target.result;
                        preview.classList.add('has-image');
                    };
                    reader.readAsDataURL(file);
                }
            });
        });
        
        // Form submission handling
        const paymentForm = document.getElementById('paymentForm');
        const submitBtn = document.getElementById('submitBtn');
        
        if (paymentForm) {
            paymentForm.addEventListener('submit', function() {
                const spinner = submitBtn.querySelector('.spinner-border');
                const text = submitBtn.querySelector('.submit-text');
                
                if (spinner && text) {
                    spinner.classList.remove('d-none');
                    text.textContent = '{{ __("Processing...") }}';
                    submitBtn.disabled = true;
                }
            });
        }

        // Auto-format numeric inputs
        document.querySelectorAll('input[type="number"]').forEach(function(input) {
            input.addEventListener('input', function() {
                this.value = this.value.replace(/[^0-9.]/g, '');
            });
        });
    });
</script>
@endpush
