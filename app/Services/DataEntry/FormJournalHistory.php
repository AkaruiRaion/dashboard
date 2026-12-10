<?php

namespace App\Services\DataEntry;

use App\Models\MoonshineUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FormJournalHistory
{
    public function record(string $form, string $key, MoonshineUser $user, array $before, ?array $after): void
    {
        DB::table('form_journal_record_history')->insert([
            'form_key' => $form, 'record_key' => $key, 'action' => $after === null ? 'delete' : 'update',
            'author_id' => $user->id, 'author_name' => $user->name,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'recorded_at' => now(),
        ]);
    }

    public function forRecord(string $form, string $key): Collection
    {
        return DB::table('form_journal_record_history')->where('form_key', $form)->where('record_key', $key)
            ->orderByDesc('id')->get()->each(function (object $row): void {
                $row->before = json_decode($row->before, true, flags: JSON_THROW_ON_ERROR);
                $row->after = $row->after === null ? null : json_decode($row->after, true, flags: JSON_THROW_ON_ERROR);
            });
    }

    public function latest(string $form): ?int
    {
        return DB::table('form_journal_record_history')->where('form_key', $form)->max('id');
    }
}
