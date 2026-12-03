<?php

namespace App\Support;

use App\Models\EmployeeReview;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Pengingat Penilaian Karyawan: atasan (approval line langsung) yang masih punya bawahan
 * tanpa penilaian (employee_reviews) untuk suatu periode 'Y-m'.
 */
final class EmployeeReviewReminder
{
    /**
     * Bawahan langsung (aktif, belum dihapus) yang belum dinilai, dikelompokkan per id atasan.
     *
     * @return Collection<int, Collection<int, User>>
     */
    public static function pendingSubordinatesBySupervisor(string $periode, ?int $supervisorId = null): Collection
    {
        return User::query()
            ->whereNotNull('approval_id')
            ->when($supervisorId !== null, fn ($query) => $query->where('approval_id', $supervisorId))
            ->whereNotIn(
                'id',
                EmployeeReview::query()->select('user_id')->where('periode', $periode),
            )
            ->orderBy('nama_lengkap')
            ->get(['id', 'approval_id', 'nama_lengkap'])
            ->groupBy(fn (User $user): int => (int) $user->approval_id);
    }

    /**
     * @return Collection<int, User>
     */
    public static function pendingSubordinatesOf(User $supervisor, string $periode): Collection
    {
        return self::pendingSubordinatesBySupervisor($periode, (int) $supervisor->id)
            ->get((int) $supervisor->id, collect());
    }

    /**
     * Daftar bernomor untuk placeholder {bawahan}.
     *
     * @param  iterable<User>  $subordinates
     */
    public static function formatList(iterable $subordinates): string
    {
        $lines = [];
        $number = 1;

        foreach ($subordinates as $subordinate) {
            $lines[] = ($number++).'. '.$subordinate->nama_lengkap;
        }

        return $lines === [] ? '-' : implode("\n", $lines);
    }
}
