<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline POS: every device that opens the POS is a till of its branch with
 * its own invoice series (MAIN-T2-00042). Sales, returns and customers made
 * on a till carry the till's own id (client_ref) so a sale sent twice is
 * saved once. Offline sales may be flagged for review when they sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('name', 60)->nullable();
            $table->string('device_id', 64);
            $table->string('device_label', 120)->nullable();
            $table->unsignedInteger('last_sale_no')->default(0);
            $table->unsignedInteger('last_return_no')->default(0);
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'number']);
            $table->index(['tenant_id', 'device_id']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('till_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
            $table->string('client_ref', 40)->nullable()->after('invoice_number');
            $table->boolean('made_offline')->default(false)->after('channel');
            $table->json('review_flags')->nullable()->after('made_offline');
            $table->dateTime('reviewed_at')->nullable()->after('review_flags');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();

            $table->unique(['tenant_id', 'client_ref']);
        });

        Schema::table('sale_returns', function (Blueprint $table) {
            $table->foreignId('till_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
            $table->string('client_ref', 40)->nullable()->after('return_number');
            $table->boolean('made_offline')->default(false)->after('status');
            $table->json('review_flags')->nullable()->after('made_offline');
            $table->dateTime('reviewed_at')->nullable()->after('review_flags');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();

            $table->unique(['tenant_id', 'client_ref']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('client_ref', 40)->nullable()->after('id');
            $table->unique(['tenant_id', 'client_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'client_ref']);
            $table->dropColumn('client_ref');
        });

        foreach (['sale_returns', 'sales'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['tenant_id', 'client_ref']);
                $table->dropConstrainedForeignId('till_id');
                $table->dropConstrainedForeignId('reviewed_by');
                $table->dropColumn(['client_ref', 'made_offline', 'review_flags', 'reviewed_at']);
            });
        }

        Schema::dropIfExists('tills');
    }
};
