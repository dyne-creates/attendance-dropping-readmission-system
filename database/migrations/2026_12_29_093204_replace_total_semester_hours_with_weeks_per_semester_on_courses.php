<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->unsignedSmallInteger('weeks_per_semester')->default(18)->after('hours_per_week');
        });

        DB::table('courses')
            ->select(['course_id', 'hours_per_week', 'total_semester_hours'])
            ->orderBy('course_id')
            ->chunkById(100, function (Collection $courses): void {
                foreach ($courses as $course) {
                    $hoursPerWeek = (int) $course->hours_per_week;
                    $weeks = $hoursPerWeek > 0
                        ? max(1, (int) round((float) $course->total_semester_hours / $hoursPerWeek))
                        : 18;

                    DB::table('courses')
                        ->where('course_id', $course->course_id)
                        ->update(['weeks_per_semester' => $weeks]);
                }
            }, 'course_id');

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('total_semester_hours');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->decimal('total_semester_hours', 6, 2)->nullable()->after('weeks_per_semester');
        });

        DB::table('courses')
            ->select(['course_id', 'hours_per_week', 'weeks_per_semester'])
            ->orderBy('course_id')
            ->chunkById(100, function (Collection $courses): void {
                foreach ($courses as $course) {
                    $totalSemesterHours = (int) $course->hours_per_week * (int) $course->weeks_per_semester;

                    DB::table('courses')
                        ->where('course_id', $course->course_id)
                        ->update(['total_semester_hours' => $totalSemesterHours]);
                }
            }, 'course_id');

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('weeks_per_semester');
        });
    }
};
