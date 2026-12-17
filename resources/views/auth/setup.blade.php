<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>الإعداد الأولي للنظام — وكالة هاشم عبده فارع البراق</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-light d-flex align-items-center" style="min-height: 100vh;">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-12 col-sm-10 col-md-7 col-lg-5">

            <div class="text-center mb-4 mt-4">
                <span class="d-inline-flex align-items-center justify-content-center bg-success rounded-3 p-3 shadow-sm mb-3" style="width:64px;height:64px;">
                    <i class="bi bi-grid-1x2-fill text-white fs-3"></i>
                </span>
                <h4 class="fw-bold mb-1">وكالة هاشم عبده فارع البراق</h4>
                <small class="text-muted">إدارة موارد المؤسسة — المحاسبة والمخازن</small>
            </div>

            <div class="card border-0 shadow rounded-3">
                <div class="card-body p-4">

                    <h5 class="card-title text-center mb-2">
                        <i class="bi bi-person-gear text-success"></i>
                        الإعداد الأولي للنظام
                    </h5>
                    <p class="text-muted small text-center mb-4">
                        مرحباً بك! أنشئ حساب <strong>مدير النظام</strong> الأول للبدء بتشغيل النظام وإدارة الصلاحيات.
                    </p>

                    @if (session('error'))
                        <div class="alert alert-danger py-2 text-center" role="alert">
                            {{ session('error') }}
                        </div>
                    @endif

                    <form method="POST" action="{{ route('setup.store') }}" novalidate>
                        @csrf

                        <div class="mb-3">
                            <label for="name" class="form-label">الاسم الكامل</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-person"></i></span>
                                <input type="text" class="form-control border-start-0 @error('name') is-invalid @enderror"
                                       id="name" name="name" value="{{ old('name') }}"
                                       placeholder="مدير النظام" required autofocus maxlength="100">
                                @error('name')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">البريد الإلكتروني</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-envelope"></i></span>
                                <input type="email" class="form-control border-start-0 @error('email') is-invalid @enderror"
                                       id="email" name="email" value="{{ old('email') }}"
                                       placeholder="admin@company.com" required autocomplete="username" maxlength="150">
                                @error('email')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="password" class="form-label">كلمة المرور</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-key"></i></span>
                                <input type="password" class="form-control border-start-0 @error('password') is-invalid @enderror"
                                       id="password" name="password" required autocomplete="new-password"
                                       placeholder="8 أحرف على الأقل">
                                <button type="button" class="btn btn-outline-secondary toggle-pw" data-target="password" tabindex="-1"
                                        aria-label="إظهار كلمة المرور">
                                    <i class="bi bi-eye"></i>
                                </button>
                                @error('password')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="password_confirmation" class="form-label">تأكيد كلمة المرور</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-key-fill"></i></span>
                                <input type="password" class="form-control border-start-0"
                                       id="password_confirmation" name="password_confirmation" required autocomplete="new-password"
                                       placeholder="أعد كتابة كلمة المرور">
                                <button type="button" class="btn btn-outline-secondary toggle-pw" data-target="password_confirmation" tabindex="-1"
                                        aria-label="إظهار تأكيد كلمة المرور">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-success w-100 py-2 fw-semibold">
                            <i class="bi bi-check-circle"></i>
                            إنشاء حساب المدير والدخول للنظام
                        </button>
                    </form>
                </div>
            </div>

            <p class="text-center text-muted small mt-3 mb-4">
                تظهر هذه الشاشة مرة واحدة فقط عند خلو قاعدة البيانات من المستخدمين
            </p>

        </div>
    </div>
</div>

<script>
    document.querySelectorAll('.toggle-pw').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const input = document.getElementById(this.dataset.target);
            if (!input) return;
            const icon = this.querySelector('i');
            const isHidden = input.type === 'password';
            input.type = isHidden ? 'text' : 'password';
            icon.classList.toggle('bi-eye', !isHidden);
            icon.classList.toggle('bi-eye-slash', isHidden);
        });
    });
</script>

</body>
</html>

