<?php

namespace Tests\Feature;

use App\Filament\Widgets\LeaderboardKPI;
use App\Models\Area;
use App\Models\Cutpoint;
use App\Models\Divisi;
use App\Models\JobLevel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class LeaderboardNameSearchTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $area = Area::create(['name' => 'Search Area']);
        $division = Divisi::create(['name' => 'Search Division', 'area_id' => $area->id]);
        $role = JobLevel::create(['name' => 'SEARCH TEST']);

        // Cutpoint berbeda supaya urutan total skor (dan peringkat) deterministik: Andi > Budi > Citra.
        foreach (['Andi Pratama' => 0, 'Budi Santoso' => 1, 'Citra Andini' => 2] as $name => $cut) {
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
    private function leaderboard(?string $search): array
    {
        $widget = resolve(LeaderboardKPI::class);
        $widget->mount(month: '2026-02');
        $widget->search = $search;

        return (new ReflectionMethod($widget, 'getLeaderboardData'))->invoke($widget);
    }

    public function test_empty_search_returns_all_rows_ranked(): void
    {
        $rows = $this->leaderboard('');

        $this->assertSame([1, 2, 3], array_column($rows, 'rank'));
        $this->assertCount(3, $rows);
    }

    public function test_search_is_case_insensitive_partial_and_keeps_original_rank(): void
    {
        $rows = $this->leaderboard('  ANDI ');

        $this->assertSame(['Andi Pratama', 'Citra Andini'], array_map(fn (array $row) => $row['user']->nama_lengkap, $rows));
        $this->assertSame([1, 3], array_column($rows, 'rank'));
    }

    public function test_search_without_match_returns_empty(): void
    {
        $this->assertSame([], $this->leaderboard('zzz-tidak-ada'));
    }

    public function test_non_string_search_from_client_is_ignored(): void
    {
        $widget = resolve(LeaderboardKPI::class);
        $widget->mount(month: '2026-02');
        $widget->search = ['andi'];

        $rows = (new ReflectionMethod($widget, 'getLeaderboardData'))->invoke($widget);

        $this->assertCount(3, $rows);
    }
}
