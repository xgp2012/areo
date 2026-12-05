<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Health of a REALITY node's disguise target.
     *
     * REALITY works by proxying probes it cannot authenticate to the real site
     * named in `dest`. If that site stops answering — it moved, it dropped TLS
     * 1.3, its certificate no longer covers the SNI we send — the disguise
     * stops working and every client fails, with nothing on the panel saying
     * why. These columns let a scheduled probe record the answer.
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->timestamp('reality_checked_at')->nullable()->after('ws_path');
            $table->boolean('reality_dest_ok')->nullable()->after('reality_checked_at');
            $table->string('reality_dest_detail', 190)->nullable()->after('reality_dest_ok');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['reality_checked_at', 'reality_dest_ok', 'reality_dest_detail']);
        });
    }
};
