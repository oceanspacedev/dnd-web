<?php

declare(strict_types=1);
use App\Filament\Pages\Dashboard as AppDashboard;
use App\Filament\Pages\DataAccessGuide;
use App\Filament\Pages\KpiStaffGuide;
use App\Filament\Pages\KpiSupervisorGuide;
use App\Filament\Pages\ScoringRulesGuide;
use App\Filament\Pages\UserPositionGuide;
use App\Filament\Resources\ApprovalRules\ApprovalRuleResource;
use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Resources\AttendanceComponents\AttendanceComponentResource;
use App\Filament\Resources\Attendances\AttendanceResource;
use App\Filament\Resources\Cutpoints\CutpointResource;
use App\Filament\Resources\Divisis\DivisiResource;
use App\Filament\Resources\EmployeeReviews\EmployeeReviewResource;
use App\Filament\Resources\JobLevels\JobLevelResource;
use App\Filament\Resources\KpiCategories\KpiCategoryResource;
use App\Filament\Resources\KpiDescriptions\KpiDescriptionResource;
use App\Filament\Resources\KpiReminderSettings\KpiReminderSettingResource;
use App\Filament\Resources\Kpis\KpiResource;
use App\Filament\Resources\Positions\PositionResource;
use App\Filament\Resources\ScoringRules\ScoringRuleResource;
use App\Filament\Resources\TeamMembers\TeamMemberResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\WorkJournals\WorkJournalResource;
use App\Models\User;
use App\Support\ObservabilityAccess;
use Apriansyahrs\MekayaTheme\Auth\MekayaChangePassword;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Pages\Dashboard;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [

    /*
    |--------------------------------------------------------------------------
    | Shield Resource
    |--------------------------------------------------------------------------
    |
    | Here you may configure the built-in role management resource. You can
    | customize the URL, choose whether to show model paths, group it under
    | a cluster, and decide which permission tabs to display.
    |
    */

    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        // Hanya permission custom di bawah yang diperiksa kode; resource, halaman, dan widget
        // dikeluarkan dari katalog (lihat 'exclude'), jadi tab-nya tidak ditampilkan.
        'tabs' => [
            'pages' => false,
            'widgets' => false,
            'resources' => false,
            'custom_permissions' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When your application supports teams, Shield will automatically detect
    | and configure the tenant model during setup. This enables tenant-scoped
    | roles and permissions throughout your application.
    |
    */

    'tenant_model' => null,

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | This value contains the class name of your user model. This model will
    | be used for role assignments and must implement the HasRoles trait
    | provided by the Spatie\Permission package.
    |
    */

    'auth_provider_model' => 'App\\Models\\User',

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    |
    | Here you may define a super admin that has unrestricted access to your
    | application. You can choose to implement this via Laravel's gate system
    | or as a traditional role with all permissions explicitly assigned.
    |
    */

    'super_admin' => [
        'enabled' => true,
        // Sama dengan App\Services\AccessRoleService::SUPER_ADMIN.
        'name' => 'super_admin',
        // false: role super_admin tidak otomatis lolos semua Gate. Hak akses masih dari DataAccessService.
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel User
    |--------------------------------------------------------------------------
    |
    | When enabled, Shield will create a basic panel user role that can be
    | assigned to users who should have access to your Filament panels but
    | don't need any specific permissions beyond basic authentication.
    |
    */

    'panel_user' => [
        // Semua karyawan boleh masuk panel (User::canAccessPanel); role panel_user tidak dipakai.
        'enabled' => false,
        'name' => 'panel_user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Builder
    |--------------------------------------------------------------------------
    |
    | You can customize how permission keys are generated to match your
    | preferred naming convention and organizational standards. Shield uses
    | these settings when creating permission names from your resources.
    |
    | Supported formats: snake, kebab, pascal, camel, upper_snake, lower_snake
    |
    | Note: The separator must not conflict with the case format's own
    | delimiter. For example, `_` cannot be used with snake/lower_snake/
    | upper_snake, and `-` cannot be used with kebab.
    |
    | When `format_custom_permission_keys` is true (default), custom
    | permissions defined below will have their keys formatted according to
    | the case setting. If your custom permissions come from external sources
    | (e.g. Terraform, Keycloak) and must remain unchanged, set this to false.
    | When using the separator in custom permission definitions, each segment
    | will be formatted independently (e.g. 'view:system_log' with pascal
    | case becomes 'View:SystemLog').
    |
    */

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        // Key custom dipakai persis seperti tertulis; tanpa ini Shield mengubah hurufnya.
        'format_custom_permission_keys' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | Shield can automatically generate Laravel policies for your resources.
    | Generated policies mirror each model's location: models under
    | app/Models map into the path below (keeping their nesting), models in
    | any other "Models" directory get a sibling "Policies" directory, and
    | vendor models fall back to the path below. When merge is enabled, the
    | methods below will be combined with any resource-specific methods you
    | define in the resources section.
    |
    */

    'policies' => [
        'path' => app_path('Policies'),
        'merge' => true,
        // Policy di app/Policies ditulis tangan (DataAccessService); Shield tidak boleh menimpanya.
        'generate' => false,
        'methods' => [
            'viewAny', 'view', 'create', 'update', 'delete', 'deleteAny', 'restore',
            'forceDelete', 'forceDeleteAny', 'restoreAny', 'replicate', 'reorder',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization
    |--------------------------------------------------------------------------
    |
    | Shield supports multiple languages out of the box. When enabled, you
    | can provide translated labels for permissions to create a more
    | localized experience for your international users.
    |
    */

    'localization' => [
        // Label permission custom dari resources/lang/vendor/filament-shield; tanpa ini Shield
        // mengubah kapitalisasi label di 'custom_permissions'.
        'enabled' => true,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | Here you can fine-tune permissions for specific Filament resources.
    | Use the 'manage' array to override the default policy methods for
    | individual resources, giving you granular control over permissions.
    |
    */

    'resources' => [
        'subject' => 'model',
        'manage' => [
            //
        ],
        // Semua resource: aksesnya diputuskan policy di app/Policies (DataAccessService), bukan permission.
        // Resource baru wajib ditambahkan di sini (dijaga ShieldPermissionCatalogTest).
        'exclude' => [
            ApprovalRuleResource::class,
            AreaResource::class,
            AttendanceComponentResource::class,
            AttendanceResource::class,
            CutpointResource::class,
            DivisiResource::class,
            EmployeeReviewResource::class,
            JobLevelResource::class,
            KpiCategoryResource::class,
            KpiDescriptionResource::class,
            KpiReminderSettingResource::class,
            KpiResource::class,
            PositionResource::class,
            // Halaman Peran diatur App\Policies\RolePolicy (hanya super admin), bukan permission *:Role.
            RoleResource::class,
            ScoringRuleResource::class,
            TeamMemberResource::class,
            UserResource::class,
            WorkJournalResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Most Filament pages only require view permissions. Pages listed in the
    | exclude array will be skipped during permission generation and won't
    | appear in your role management interface.
    |
    */

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        // Semua halaman: tidak ada yang diperiksa lewat permission. Halaman baru wajib ditambahkan di sini.
        'exclude' => [
            Dashboard::class,
            AppDashboard::class,
            DataAccessGuide::class,
            KpiStaffGuide::class,
            KpiSupervisorGuide::class,
            MekayaChangePassword::class,
            ScoringRulesGuide::class,
            UserPositionGuide::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    |
    | Like pages, widgets typically only need view permissions. Add widgets
    | to the exclude array if you don't want them to appear in your role
    | management interface.
    |
    */

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Permissions
    |--------------------------------------------------------------------------
    |
    | Sometimes you need permissions that don't map to resources, pages, or
    | widgets. Define any custom permissions here and they'll be available
    | when editing roles in your application.
    |
    | Keys are formatted per the Permission Builder settings above; set
    | permissions.format_custom_permission_keys to false to use them as-is.
    |
    */

    // Satu-satunya permission yang diperiksa kode. Jangkauan data penuh tetap syarat pertama
    // (App\Support\ObservabilityAccess, App\Models\User::canImpersonate()).
    'custom_permissions' => [
        ...ObservabilityAccess::shieldPermissions(),
        User::IMPERSONATE_PERMISSION => 'Masuk sebagai akun lain',
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity Discovery
    |--------------------------------------------------------------------------
    |
    | By default, Shield only looks for entities in your default Filament
    | panel. Enable these options if you're using multiple panels and want
    | Shield to discover entities across all of them.
    |
    */

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Policy
    |--------------------------------------------------------------------------
    |
    | Shield can automatically register a policy for role management itself.
    | This lets you control who can manage roles using Laravel's built-in
    | authorization system. Requires a RolePolicy class in your app.
    |
    */

    // App\Policies\RolePolicy didaftarkan eksplisit di AppServiceProvider, tidak bergantung pada
    // pengecekan file oleh Shield.
    'register_role_policy' => false,

];
