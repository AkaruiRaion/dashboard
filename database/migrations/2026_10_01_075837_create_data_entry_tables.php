<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('data_entry_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('division_id')->constrained('divisions')->restrictOnDelete();
            $table->string('form_key', 50);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['division_id', 'form_key']);
        });

        Schema::create('data_entry_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assignment_id')->constrained('data_entry_assignments')->restrictOnDelete();
            $table->date('report_date');
            $table->string('status', 16)->default('draft');
            $table->json('values')->nullable();
            $table->json('no_events')->nullable();
            $table->text('note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'report_date']);
            $table->index(['report_date', 'status']);
        });

        Schema::create('data_entry_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->string('table_key', 50);
            $table->unsignedInteger('position');
            $table->json('data');
            $table->unique(['report_id', 'table_key', 'position']);
        });

        Schema::create('data_entry_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 16);
            $table->foreignId('user_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['report_id', 'version']);
        });

        Schema::create('data_entry_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('data_entry_reports')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('disk')->default('local');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });

        $this->assignExistingDivisions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('data_entry_attachments');
        Schema::dropIfExists('data_entry_revisions');
        Schema::dropIfExists('data_entry_rows');
        Schema::dropIfExists('data_entry_reports');
        Schema::dropIfExists('data_entry_assignments');
    }

    private function assignExistingDivisions(): void
    {
        $workshops = ['ц.18', 'ц.10', 'ц.5', 'ц.17', 'ц.11', 'ц.6', 'ц.2', 'ц.9', 'ц.1', 'уч.4', 'иц'];
        $technicalOwner = 'главныйинженер—главныйконструктор';
        $assignments = [
            'attendance' => [...$workshops, 'утк', 'опим', 'фэо', 'гпа', 'пдо', 'главныйтехнолог', 'главныйметаллург', 'главныймеханик', $technicalOwner, 'директорпозакупкам', 'ц.137'],
            'quality' => ['утк'],
            'production' => [...$workshops, 'пдо', 'гпа'],
            'availability' => [...$workshops, 'ц.415', 'ц.420'],
            'trials' => ['гпа', 'ц.420'],
            'emergency' => ['пдо'],
            'technical' => [$technicalOwner],
            'schedules' => [$technicalOwner],
            'research' => [$technicalOwner],
            'equipment' => ['главныймеханик'],
            'purchases' => ['директорпозакупкам'],
            'nomenclature' => ['фэо'],
            'sales' => ['опим'],
            'service' => ['осо'],
        ];
        $aliases = [
            'службадиректорапоэкономикеифинансам' => 'фэо',
            'производствогпа' => 'гпа',
            'гл.технолог' => 'главныйтехнолог',
            'гл.металлург' => 'главныйметаллург',
            'гл.механик' => 'главныймеханик',
            'гл.инженер-гл.конструктор' => $technicalOwner,
            'гл.инженер—гл.конструктор' => $technicalOwner,
            'главныйинженер-главныйконструктор' => $technicalOwner,
        ];
        $timestamp = now();

        DB::table('divisions')->select(['id', 'name'])->orderBy('id')->chunkById(100, function ($divisions) use ($assignments, $aliases, $timestamp): void {
            $rows = [];

            foreach ($divisions as $division) {
                $name = mb_strtolower((string) preg_replace('/\s+/u', '', $division->name));
                $name = (string) preg_replace('/^цех\.?/', 'ц.', $name);
                $name = $aliases[$name] ?? $name;

                foreach ($assignments as $formKey => $owners) {
                    if (in_array($name, $owners, true)) {
                        $rows[] = [
                            'division_id' => $division->id,
                            'form_key' => $formKey,
                            'is_active' => true,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ];
                    }
                }
            }

            if ($rows !== []) {
                DB::table('data_entry_assignments')->insert($rows);
            }
        });
    }
};
