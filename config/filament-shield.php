<?php

declare(strict_types=1);
use App\Domains\Foundation\Models\User;
use App\Filament\Guru\Pages\BukuTamu\DaftarTamu as GuruDaftarTamu;
use App\Filament\Guru\Pages\BukuTamu\RekapTamu as GuruRekapTamu;
use App\Filament\Guru\Pages\CatatPelanggaran;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\IsiJurnal;
use App\Filament\Guru\Pages\MengajarDiLuarJadwal;
use App\Filament\Guru\Pages\ProfilPoinSiswa;
use App\Filament\Guru\Pages\RekapKelas;
use App\Filament\Guru\Pages\TindakLanjut;
use App\Filament\Pages\CatatanPrestasi;
use App\Filament\Pages\DaftarTamu;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\KelolaBukuTamu;
use App\Filament\Pages\KelolaHariWajibPtk;
use App\Filament\Pages\KelolaJadwalJamPelajaran;
use App\Filament\Pages\KelolaPengaturanPerpustakaan;
use App\Filament\Pages\KelolaPengaturanPresensi;
use App\Filament\Pages\KelolaPengaturanSekolah;
use App\Filament\Pages\KelolaRosterPelajaran;
use App\Filament\Pages\KiosPresensi;
use App\Filament\Pages\LaporanPresensiHarian;
use App\Filament\Pages\LihatJadwal;
use App\Filament\Pages\LihatKesehatanServer;
use App\Filament\Pages\LihatRekapBukuTamu;
use App\Filament\Pages\LihatRekapPerpustakaan;
use App\Filament\Pages\RekapBebanMengajar;
use App\Filament\Pages\RekapPresensi;
use App\Filament\Pages\SusunRoster;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\AturanPoins\AturanPoinResource;
use App\Filament\Resources\HariLiburs\HariLiburResource;
use App\Filament\Resources\KartuPresensis\KartuPresensiResource;
use App\Filament\Resources\KelompokMapelPilihans\KelompokMapelPilihanResource;
use App\Filament\Resources\KodeSurats\KodeSuratResource;
use App\Filament\Resources\MataPelajarans\MataPelajaranResource;
use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use App\Filament\Resources\PenggantianGurus\PenggantianGuruResource;
use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use App\Filament\Resources\PeriodeKhususes\PeriodeKhususResource;
use App\Filament\Resources\PermohonanPresensis\PermohonanPresensiResource;
use App\Filament\Resources\PertemuanKelas\PertemuanKelasResource;
use App\Filament\Resources\PolaJams\PolaJamResource;
use App\Filament\Resources\PresensiHarians\PresensiHarianResource;
use App\Filament\Resources\Ptks\PtkResource;
use App\Filament\Resources\Rombels\RombelResource;
use App\Filament\Resources\Siswas\SiswaResource;
use App\Filament\Resources\StatusKepegawaians\StatusKepegawaianResource;
use App\Filament\Resources\TahunAjarans\TahunAjaranResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\WaliMurids\WaliMuridResource;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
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
        'tabs' => [
            'pages' => true,
            'widgets' => true,
            'resources' => true,
            'custom_permissions' => false,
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

    'auth_provider_model' => User::class,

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
        'name' => 'super_admin',
        'define_via_gate' => true,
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
        'format_custom_permission_keys' => true,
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
        'path' => app_path('Domains/Foundation/Policies'),
        'merge' => true,
        'generate' => true,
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
        'enabled' => false,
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
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
        ],
        'exclude' => [
            UserResource::class,
            ActivityLogResource::class,
            TahunAjaranResource::class,
            MataPelajaranResource::class,
            RombelResource::class,
            PenugasanMengajarResource::class,
            KelompokMapelPilihanResource::class,
            PolaJamResource::class,
            PeriodeKhususResource::class,
            StatusKepegawaianResource::class,
            PtkResource::class,
            SiswaResource::class,
            WaliMuridResource::class,
            HariLiburResource::class,
            PengecualianWaktuPresensiResource::class,
            KartuPresensiResource::class,
            PresensiHarianResource::class,
            PenggantianGuruResource::class,
            PertemuanKelasResource::class,
            AturanPoinResource::class,
            KodeSuratResource::class,
            PermohonanPresensiResource::class,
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
        'exclude' => [
            Dashboard::class,
            KelolaPengaturanSekolah::class,
            RekapBebanMengajar::class,
            KelolaPengaturanPresensi::class,
            KelolaPengaturanPerpustakaan::class,
            LihatRekapPerpustakaan::class,
            DaftarTamu::class,
            LihatRekapBukuTamu::class,
            KelolaBukuTamu::class,
            KelolaHariWajibPtk::class,
            KelolaJadwalJamPelajaran::class,
            KelolaRosterPelajaran::class,
            SusunRoster::class,
            LihatJadwal::class,
            KiosPresensi::class,
            LaporanPresensiHarian::class,
            RekapPresensi::class,
            LihatKesehatanServer::class,
            CatatanPrestasi::class,
            // Panel guru: aksesnya dari data (User::canAccessPanel, Policy), bukan izin Shield.
            GuruDaftarTamu::class,
            GuruRekapTamu::class,
            HariIni::class,
            IsiJurnal::class,
            MengajarDiLuarJadwal::class,
            RekapKelas::class,
            CatatPelanggaran::class,
            TindakLanjut::class,
            ProfilPoinSiswa::class,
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

    'custom_permissions' => [],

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

    'register_role_policy' => true,

];
