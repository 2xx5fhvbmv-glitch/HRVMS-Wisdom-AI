<!doctype html>
<html lang=en data-bs-theme=auto>

<head>
    <meta charset=utf-8>
    <meta name=viewport content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex">
    @include('resorts.layouts._design_tokens')
    <link href="{{ URL::asset('resorts_assets/css/bootstrap.min.css')}}" rel=stylesheet>
    <link href="{{ URL::asset('resorts_assets/css/slick-theme.css')}}" rel=stylesheet>
    <link href="{{ URL::asset('resorts_assets/css/slick.css')}}" rel=stylesheet>
    <link href="{{ URL::asset('resorts_assets/css/all.min.css')}}" rel=stylesheet>
    <link href="{{ URL::asset('resorts_assets/css/default.css')}}?v={{ @filemtime(public_path('resorts_assets/css/default.css')) }}" rel=stylesheet>
    <link href="{{ URL::asset('resorts_assets/css/media.css')}}" rel=stylesheet>
    <link rel="stylesheet" href="{{ URL::asset('resorts_assets/css/wai-toast.css') }}?v={{ @filemtime(public_path('resorts_assets/css/wai-toast.css')) }}">
    @include('resorts._emotional_buttons_v2_styles')
    <link rel="icon" type="image/png" sizes="32x32" href="{{ URL::asset('resorts_assets/images//favicon-32x32.png')}}">
    <title>HRVMS | Set Your Password</title>
</head>

{{-- Temporary clinic doctor: set-password page from the account email (TemporaryDoctorSetPasswordController). --}}
<body class="login-body">
    <div class="row g-0 h-100">
        @include('resorts.auth._left')
        <div class=" col-md-6">
            <div class="login-right">
                <div class="login-form">
                    <h3>Set your Clinic password</h3>
                @if (!$valid)
                    <div class="alert alert-danger" id="link-invalid">This link is invalid or has expired. Please ask HR to send a new one.</div>
                @else
                    <div id="set-done" class="alert alert-success" style="display:none;"></div>
                    <form id="formSetPassword" method="post" action="{{ route('resort.clinic-doctor.set-password.submit') }}">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">
                        <input type="hidden" name="email" value="{{ $email }}">
                        <div class="mb-4">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" value="{{ $email }}" readonly>
                        </div>
                        <div class="mb-4">
                            <label for="password" class="form-label">New Password</label>
                            <input type="password" name="password" id="password" class="form-control" autocomplete="new-password" required minlength="12">
                            <div class="form-text">At least 12 characters, with an uppercase letter, a lowercase letter and a number.</div>
                        </div>
                        <div class="mb-4">
                            <label for="password_confirmation" class="form-label">Confirm Password</label>
                            <input type="password" name="password_confirmation" id="password_confirmation" class="form-control" autocomplete="new-password" required minlength="12">
                        </div>
                        <div class="text-center">
                            <button type="submit" class="btn eb-btn-primary btn-theme">Set password</button>
                        </div>
                    </form>
                @endif
                </div>
                <div class="footer">© Wisdom AI Pvt Ltd | Every Data Shielded | Creativity Secured | All innovations Protected.</div>
            </div>
        </div>
    </div>

    <script src="{{ URL::asset('resorts_assets/js/jquery.min.js') }}"></script>
    <script src="{{ URL::asset('resorts_assets/js/slick.min.js') }}"></script>
    <script src="{{ URL::asset('resorts_assets/js/wai-toast.js') }}?v={{ @filemtime(public_path('resorts_assets/js/wai-toast.js')) }}"></script>
    <script>
    $(function () {
        $(".login-slider").slick({ dots: true, arrows: false, infinite: true, slidesToShow: 1, slidesToScroll: 1 });
        $('#formSetPassword').on('submit', function (e) {
            e.preventDefault();
            var form = this, $btn = $(form).find('button[type="submit"]');
            var pw = $('#password').val();
            if (!/[a-z]/.test(pw) || !/[A-Z]/.test(pw) || !/[0-9]/.test(pw)) {
                return wisdomToast('error', 'Error', 'Password must include an uppercase letter, a lowercase letter and a number.');
            }
            if (pw !== $('#password_confirmation').val()) {
                return wisdomToast('error', 'Error', 'The passwords must match.');
            }
            $btn.prop('disabled', true);
            $.ajax({ url: $(form).attr('action'), method: 'POST', data: $(form).serialize(), dataType: 'json' })
                .done(function (resp) {
                    if (resp && resp.success) {
                        $(form).remove();
                        $('#set-done').text(resp.msg).show();
                    } else {
                        $btn.prop('disabled', false);
                        wisdomToast('error', 'Error', (resp && resp.msg) || 'Something went wrong. Please try again.');
                    }
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false);
                    var msg = xhr.status === 429 ? 'Too many attempts — please try again in a minute.' : 'Something went wrong. Please try again.';
                    if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                        var errs = xhr.responseJSON.errors, k = Object.keys(errs)[0];
                        msg = errs[k][0] || msg;
                    }
                    wisdomToast('error', 'Error', msg);
                });
        });
    });
    </script>
</body>
</html>
