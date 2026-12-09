<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\MoonshineUser;
use App\Services\DataEntry\ReportingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MeetingReportPublications
{
    /** @param array<string,array{theses:?string,full_text:?string}> $cards
     * @return array{published:int,unchanged:int}
     */
    public function publish(string $date, array $cards, string $source, MoonshineUser $publisher): array
    {
        if ($cards === []) {
            return ['published' => 0, 'unchanged' => 0];
        }

        return DB::transaction(function () use ($date, $cards, $source, $publisher): array {
            DB::table('report_meetings')->insertOrIgnore(['date' => $date]);
            DB::table('report_meetings')->where('date', $date)->lockForUpdate()->firstOrFail();
            $current = $this->current($date);
            $publishedAt = now();
            $revisions = [];
            foreach ($cards as $key => $card) {
                $previous = $current->get($key);
                $theses = $card['theses'] !== ($previous['theses'] ?? null) ? $card['theses'] : null;
                $fullText = $card['full_text'] !== ($previous['fullText'] ?? null) ? $card['full_text'] : null;
                if ($theses === null && $fullText === null) {
                    continue;
                }

                $revisions[] = [
                    'meeting_date' => $date, 'participant_key' => $key,
                    'theses' => $theses, 'full_text' => $fullText, 'source_file' => mb_substr($source, 0, 255),
                    'published_by' => $publisher->id, 'publisher_name' => $publisher->name, 'published_at' => $publishedAt,
                ];
            }

            if ($revisions !== []) {
                DB::table('meeting_report_revisions')->insert($revisions);
            }

            return ['published' => count($revisions), 'unchanged' => count($cards) - count($revisions)];
        }, attempts: 3);
    }

    /** @return Collection<string,array{theses:?string,fullText:?string,thesesSource:?array,fullTextSource:?array}> */
    public function current(string $date): Collection
    {
        $latest = DB::table('meeting_report_revisions')->where('meeting_date', $date)->groupBy('participant_key')
            ->select('participant_key')
            ->selectRaw('MAX(CASE WHEN theses IS NOT NULL THEN id END) AS theses_id, MAX(CASE WHEN full_text IS NOT NULL THEN id END) AS full_text_id');

        return DB::query()->fromSub($latest, 'latest')
            ->leftJoin('meeting_report_revisions as theses', 'theses.id', '=', 'latest.theses_id')
            ->leftJoin('meeting_report_revisions as full', 'full.id', '=', 'latest.full_text_id')
            ->get([
                'latest.participant_key', 'theses.theses', 'full.full_text',
                'theses.id as theses_id', 'theses.source_file as theses_file', 'theses.publisher_name as theses_publisher', 'theses.published_at as theses_date',
                'full.id as full_id', 'full.source_file as full_file', 'full.publisher_name as full_publisher', 'full.published_at as full_date',
            ])->mapWithKeys(fn (object $row): array => [$row->participant_key => [
                'theses' => $row->theses,
                'fullText' => $row->full_text,
                'thesesSource' => $this->source($row->theses_id, $row->theses_file, $row->theses_publisher, $row->theses_date),
                'fullTextSource' => $this->source($row->full_id, $row->full_file, $row->full_publisher, $row->full_date),
            ]]);
    }

    /** @return array{expected:int,published:int} */
    public function coverageSummary(string $date): array
    {
        $participants = array_keys(config('meeting_reports.participants'));
        $published = DB::table('meeting_report_revisions')->where('meeting_date', $date)
            ->whereIn('participant_key', $participants)
            ->where(fn (Builder $query): Builder => $query->whereNotNull('theses')->orWhereNotNull('full_text'))
            ->distinct()->count('participant_key');

        return ['expected' => count($participants), 'published' => $published];
    }

    /** @return array{revision:int,file:string,publisher:string,publishedAt:string}|null */
    private function source(?int $revision, ?string $file, ?string $publisher, ?string $publishedAt): ?array
    {
        if ($revision === null) {
            return null;
        }

        return [
            'revision' => $revision, 'file' => $file, 'publisher' => $publisher,
            'publishedAt' => CarbonImmutable::parse($publishedAt)->setTimezone(ReportingCalendar::ZONE)->format('d.m.Y H:i'),
        ];
    }

    /** @return list<string> */
    public function datesThrough(string $date): array
    {
        return DB::table('report_meetings')->where('date', '<=', $date)->orderBy('date')->pluck('date')->all();
    }

    public function journal(?string $date = null): Paginator
    {
        return DB::table('meeting_report_revisions')->orderByDesc('id')
            ->when($date !== null, fn ($query) => $query->where('meeting_date', $date))
            ->select(['id', 'meeting_date', 'participant_key', 'source_file', 'publisher_name', 'published_at'])
            ->selectRaw('theses IS NOT NULL AS changed_theses, full_text IS NOT NULL AS changed_full_text')
            ->simplePaginate(30, pageName: 'revisions')
            ->appends($date === null ? [] : ['date' => $date]);
    }
}
