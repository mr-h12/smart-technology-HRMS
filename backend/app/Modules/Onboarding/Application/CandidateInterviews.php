<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Infrastructure\Eloquent\Candidate;
use App\Modules\Onboarding\Infrastructure\Eloquent\CandidateInterview;
use App\Support\Database\ConcurrencyConflict;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * A candidate's interviews «المقابلات» (recruitment, owner 2026-12-15): HR records each one (when, the interviewer's typed name, pending /
 * passed / failed, a note). They never move the candidate's stage. A hired candidate's interviews are kept as they were.
 */
final class CandidateInterviews
{
    /** @return list<array<string, mixed>> by time, latest first */
    public function all(string $candidateId): array
    {
        Candidate::findOrFail($candidateId);

        return array_values(CandidateInterview::where('candidate_id', $candidateId)->orderByDesc('at')->orderByDesc('id')->get()->map(fn (CandidateInterview $i) => self::row($i))->all());
    }

    /**
     * @param  array<string, mixed>  $data  at (Cairo local "Y-m-d H:i"), interviewer, result, note
     * @return array<string, mixed>
     */
    public function add(string $candidateId, array $data): array
    {
        return DB::transaction(function () use ($candidateId, $data): array {
            Candidates::editable($candidateId);

            return self::row(CandidateInterview::create([...self::stored($data), 'candidate_id' => $candidateId, 'version' => 1])->refresh());
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function change(string $candidateId, string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($candidateId, $id, $version, $data): array {
            Candidates::editable($candidateId);
            $i = $this->locked($candidateId, $id, $version);
            $i->fill([...self::stored($data), 'version' => $version + 1])->save();

            return self::row($i->refresh());
        });
    }

    public function remove(string $candidateId, string $id, int $version): void
    {
        DB::transaction(function () use ($candidateId, $id, $version): void {
            Candidates::editable($candidateId);
            $this->locked($candidateId, $id, $version)->delete();
        });
    }

    private function locked(string $candidateId, string $id, int $version): CandidateInterview
    {
        $i = CandidateInterview::where('candidate_id', $candidateId)->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($i->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $i;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stored(array $data): array
    {
        if (isset($data['at'])) {
            $data['at'] = CarbonImmutable::createFromFormat('Y-m-d H:i', (string) $data['at'], 'Africa/Cairo')?->utc();
        }

        return $data;
    }

    /** @return array<string, mixed> `at` as Cairo local "Y-m-d H:i" */
    public static function row(CandidateInterview $i): array
    {
        return [
            'id' => $i->id, 'candidate_id' => $i->candidate_id, 'at' => $i->at->setTimezone('Africa/Cairo')->format('Y-m-d H:i'),
            'interviewer' => $i->interviewer, 'result' => $i->result, 'note' => $i->note, 'version' => $i->version,
        ];
    }
}
