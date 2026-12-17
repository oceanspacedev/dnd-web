<?php

namespace Tests;

use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use ReflectionProperty;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        self::clearEloquentGuardableColumns();

        parent::setUp();

        // Tes tidak bergantung pada hasil `npm run build` (public/build/manifest.json).
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        self::clearEloquentGuardableColumns();
    }

    /**
     * Eloquent menyimpan daftar kolom tabel per model secara static untuk model ber-$guarded. Tes yang membangun
     * skema sendiri (mis. tabel users versi kecil) tidak boleh mewariskan daftar itu ke tes berikutnya: kolom yang
     * tidak ada di daftar lama diam-diam dibuang saat create/fill.
     */
    private static function clearEloquentGuardableColumns(): void
    {
        (new ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    /**
     * Filament 5 keeps flashed notifications in the mailbox cache, not the session list.
     *
     * @return list<array<string, mixed>>
     */
    protected function filamentNotifications(): array
    {
        $mailbox = app(NotificationMailbox::class);

        if ($mailbox->hasPendingNotifications()) {
            $mailbox->flush();
        }

        $scope = session()->get('filament.notifications.mailbox');

        if (! is_string($scope) || $scope === '') {
            return [];
        }

        $entries = Cache::store(config('filament.cache_store'))->get('filament:notifications:'.$scope) ?? [];
        $notifications = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $notification = $entry['notification'] ?? $entry;

            if (is_string($notification)) {
                $notification = unserialize($notification, ['allowed_classes' => [HtmlString::class]]);
            }

            if (! is_array($notification)) {
                continue;
            }

            if ($notification['body'] instanceof HtmlString) {
                $notification['body'] = (string) $notification['body'];
            }

            $notifications[] = $notification;
        }

        return $notifications;
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastFilamentNotification(): array
    {
        $notifications = $this->filamentNotifications();

        return $notifications === [] ? [] : $notifications[array_key_last($notifications)];
    }

    protected function forgetFilamentNotifications(): void
    {
        $scope = session()->get('filament.notifications.mailbox');

        if (is_string($scope) && $scope !== '') {
            Cache::store(config('filament.cache_store'))->forget('filament:notifications:'.$scope);
        }
    }
}
