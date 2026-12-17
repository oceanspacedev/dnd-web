<?php

namespace Tests\Concerns;

/**
 * Menjalankan tes dengan ACCESS_DRIVER=spatie. Dipakai subclass tes akses yang sudah ada supaya seluruh
 * perilakunya diuji ulang di mode 'spatie' (paritas dengan mode 'legacy').
 */
trait UsesSpatieAccessDriver
{
    /** Dipanggil otomatis oleh TestCase Laravel (setUpTraits) sebelum isi setUp() kelas tes. */
    protected function setUpUsesSpatieAccessDriver(): void
    {
        config(['access.driver' => 'spatie']);
    }
}
