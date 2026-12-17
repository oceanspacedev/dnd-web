<?php

namespace Tests\Feature;

use App\Filament\Widgets\LeaderboardKPI;
use App\Models\Area;
use App\Models\Cutpoint;
use App\Models\Divisi;
use App\Models\JobLevel;
use App\Models\User;
use App\Services\ScoringRuleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regresi Laravel 13: config cache serializable_classes=false, sehingga payload cache yang berisi
 * model Eloquent kembali sebagai __PHP_Incomplete_Class dari store nyata (file/database/redis).
 * Driver array (default phpunit.xml) tidak serialize, jadi tes ini sementara memakai store file.
 */
class LeaderboardCacheRoundTripTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'file']);
        Cache::clear();

        $area = Area::create(['name' => 'Cache Area']);
        $division = Divisi::create(['name' => 'Cache Division', 'area_id' => $area->id]);
        $role = JobLevel::create(['name' => 'CACHE TEST']);

        foreach (['Andi Pratama' => 0, 'Budi Santoso' => 1] as $name => $cut) {
            $user = User::create([
                'nama_lengkap' => $name,
                'username' => str($name)->slug()->toString(),
                'password' => bcrypt('password'),
                'role_id' => $role->id,
                'area_id' => $area->id,
                'divisi_id' => $division->id,
                'd' => false, 'dr' => false, 'wn' => false, 'wr' => false, 'mn' => false, 'mr' => false,
            ]);

            if ($cut > 0) {
                Cutpoint::create(['user_id' => $user->id, 'periode' => '2026-02', 'point' => $cut, 'description' => 'test']);
            }

            $this->users[] = $user;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leaderboard(): array
    {
        $widget = resolve(LeaderboardKPI::class);
        $widget->mount(month: '2026-02');

        return (new ReflectionMethod($widget, 'getLeaderboardData'))->invoke($widget);
    }

    public function test_cached_payload_is_scalar_and_second_load_has_usable_users(): void
    {
        $first = $this->leaderboard();

        $this->assertCount(2, $first);

        // Payload yang benar-benar tersimpan di store file: skalar saja, tanpa model.
        $key = 'leaderboard:panel:2026-02:::r'.ScoringRuleService::cacheVersion();
        $payload = Cache::get($key);

        $this->assertIsArray($payload);
        $this->assertNotEmpty($payload);
        foreach ($payload as $row) {
            $this->assertIsInt($row['user_id']);
            $this->assertArrayNotHasKey('user', $row);
        }

        // Panggilan kedua membaca dari cache (cutpoint yang diubah tidak ikut terhitung ulang).
        Cutpoint::query()->update(['point' => 99]);
        $second = $this->leaderboard();

        $this->assertSame(array_column($first, 'totalScore'), array_column($second, 'totalScore'));

        foreach ($second as $row) {
            $this->assertInstanceOf(User::class, $row['user']);
        }

        // Data yang dipakai blade/widget: nama, relasi divisi & area, area_id untuk scope.
        $this->assertSame(['Andi Pratama', 'Budi Santoso'], array_map(
            static fn (array $row) => $row['user']->nama_lengkap,
            $second,
        ));
        $this->assertSame('Cache Division', $second[0]['user']->divisi->name);
        $this->assertSame('Cache Area', $second[0]['user']->area->name);
        $this->assertSame([1, 2], array_column($second, 'rank'));
    }

    public function test_search_and_scope_still_work_on_cached_rows(): void
    {
        $this->leaderboard();

        $widget = resolve(LeaderboardKPI::class);
        $widget->mount(month: '2026-02');
        $widget->search = 'andi';

        $rows = (new ReflectionMethod($widget, 'getLeaderboardData'))->invoke($widget);

        $this->assertSame(['Andi Pratama'], array_map(
            static fn (array $row) => $row['user']->nama_lengkap,
            $rows,
        ));
        $this->assertSame([1], array_column($rows, 'rank'));
    }
}
