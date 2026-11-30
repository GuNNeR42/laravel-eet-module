<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eet_sales', function (Blueprint $table): void {
            $table->dateTime('deadline_at')->nullable();
            $table->dateTime('deadline_warned_at')->nullable();
        });

        // occurredAt + 48 h in real time, stored in the application timezone (R109)
        DB::table('eet_sales')->select(['id', 'occurred_at'])->orderBy('id')
            ->chunkById(500, function (Collection $sales): void {
                foreach ($sales as $sale) {
                    $occurredAt = CarbonImmutable::createFromFormat('Y-m-d\TH:i:sP', (string) $sale->occurred_at)
                        ?: CarbonImmutable::parse((string) $sale->occurred_at);

                    DB::table('eet_sales')->where('id', $sale->id)->update([
                        'deadline_at' => $occurredAt->addHours(48)->setTimezone(date_default_timezone_get()),
                    ]);
                }
            });

        Schema::table('eet_sales', function (Blueprint $table): void {
            $table->dateTime('deadline_at')->nullable(false)->change();
            $table->index('deadline_at');
        });
    }

    public function down(): void
    {
        Schema::table('eet_sales', function (Blueprint $table): void {
            $table->dropIndex(['deadline_at']);
            $table->dropColumn(['deadline_at', 'deadline_warned_at']);
        });
    }
};
