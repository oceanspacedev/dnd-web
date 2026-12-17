<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sumber "siapa ADMIN / super admin"
    |--------------------------------------------------------------------------
    |
    | 'legacy' : Jabatan ADMIN + users.data_access (aturan lama).
    | 'spatie' : role spatie `super_admin` dan `Admin Badan Usaha`, hasil proyeksi
    |            App\Services\AccessRoleService dari aturan lama.
    |
    | Nilai lain dianggap 'legacy'. Pindah ke 'spatie' hanya setelah
    | `php artisan access:sync-roles --dry-run` melaporkan "Paritas: 0 selisih".
    | Dibaca App\Services\DataAccessService; lihat README "Jabatan dan Peran".
    |
    */

    'driver' => env('ACCESS_DRIVER', 'legacy'),

];
