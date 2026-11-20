<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deals (bundles, buy X get Y, multi-buy, % / amount off), the online stock
 * reserve per colour/size, cash on delivery per product, and POS coupons.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Pieces of each colour/size kept for the shop: online can only sell what is above it.
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unsignedInteger('online_reserve')->default(0)->after('alert_quantity');
        });

        // Off = the online store asks for payment in advance for this product.
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('allow_cod')->default(true)->after('show_online');
        });

        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 20);                       // bundle | bxgy | multibuy | discount
            $table->string('channel', 10)->default('both');   // online | pos | both
            $table->decimal('price', 14, 2)->nullable();      // bundle / multi-buy price
            $table->unsignedSmallInteger('buy_qty')->nullable(); // bxgy: X, multi-buy: pieces
            $table->unsignedSmallInteger('get_qty')->nullable(); // bxgy: Y free
            $table->string('discount_type', 10)->nullable();  // percent | fixed (per piece)
            $table->decimal('discount_value', 14, 2)->nullable();
            $table->unsignedSmallInteger('max_per_bill')->nullable();
            $table->date('starts_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('deal_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->json('product_ids')->nullable();
            $table->json('category_ids')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        // A sale line that belongs to a deal. Lines sharing a deal_group were
        // sold together and are returned together.
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('deal_id')->nullable()->after('discount')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('deal_group')->nullable()->after('deal_id');
            $table->string('deal_name', 120)->nullable()->after('deal_group');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('discount', 14, 2)->default(0)->after('unit_price');
            $table->foreignId('deal_id')->nullable()->after('discount')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('deal_group')->nullable()->after('deal_id');
            $table->string('deal_name', 120)->nullable()->after('deal_group');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('deal_discount', 14, 2)->default(0)->after('subtotal');
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->string('channel', 10)->default('both')->after('type');
            $table->foreignId('created_by')->nullable()->after('is_active')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });

        // Existing codes were made for the online store; keep them there.
        DB::table('coupons')->update(['channel' => 'online']);

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('discount')->constrained()->nullOnDelete();
            $table->string('coupon_code', 40)->nullable()->after('coupon_id');
            $table->decimal('coupon_discount', 14, 2)->default(0)->after('coupon_code');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn(['coupon_code', 'coupon_discount']);
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn('channel');
        });

        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('deal_discount'));

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deal_id');
            $table->dropColumn(['discount', 'deal_group', 'deal_name']);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deal_id');
            $table->dropColumn(['deal_group', 'deal_name']);
        });

        Schema::dropIfExists('deal_parts');
        Schema::dropIfExists('deals');

        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('allow_cod'));
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('online_reserve'));
    }
};
