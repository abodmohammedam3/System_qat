<ul class="nav nav-tabs mb-3" id="systemSettingsTabs" role="tablist">

    <li class="nav-item" role="presentation">
        <button class="nav-link active"
                type="button"
                data-bs-toggle="tab"
                data-bs-target="#tab-backup"
                role="tab">
            <i class="bi bi-shield-check"></i>
            النسخ الاحتياطي
        </button>
    </li>

    <li class="nav-item" role="presentation">
        <button class="nav-link {{ ($activeTab ?? 'backup') === 'users' ? 'active' : '' }}"
                type="button"
                data-bs-toggle="tab"
                data-bs-target="#tab-users"
                role="tab">
            <i class="bi bi-people"></i>
            المستخدمون والأدوار
        </button>
    </li>

    <li class="nav-item" role="presentation">
        <button class="nav-link {{ ($activeTab ?? 'backup') === 'closings' ? 'active' : '' }}"
                type="button"
                data-bs-toggle="tab"
                data-bs-target="#tab-closings"
                role="tab">
            <i class="bi bi-lock"></i>
            الأقفالات
        </button>
    </li>

    <li class="nav-item" role="presentation">
        <button class="nav-link {{ ($activeTab ?? 'backup') === 'general' ? 'active' : '' }}"
                type="button"
                data-bs-toggle="tab"
                data-bs-target="#tab-general"
                role="tab">
            <i class="bi bi-sliders"></i>
            السياسات المحاسبية
        </button>
    </li>

    <li class="nav-item" role="presentation">
        <button class="nav-link disabled"
                type="button"
                role="tab">
            <i class="bi bi-building"></i>
            الشركة (قريباً)
        </button>
    </li>

    <li class="nav-item" role="presentation">
        <button class="nav-link disabled"
                type="button"
                role="tab">
            <i class="bi bi-palette"></i>
            المظهر (قريباً)
        </button>
    </li>

</ul>
