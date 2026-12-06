<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->foreignId('shipping_address_id')->nullable()->after('delivery_details')->constrained('party_addresses')->restrictOnDelete();
            $table->json('shipping_address_snapshot')->nullable()->after('shipping_address_id');
            $table->boolean('collect_on_delivery')->default(false)->after('shipping_address_snapshot');
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
        });
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->decimal('packed_quantity', 18, 6)->default(0)->after('invoiced_quantity');
        });
        Schema::table('sales_fulfillments', function (Blueprint $table) {
            $table->string('delivery_status', 16)->default('dispatched')->after('status');
            $table->timestamp('delivered_at')->nullable();
            $table->string('received_by_name', 160)->nullable();
            $table->text('delivery_note')->nullable();
            $table->foreignId('delivery_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('sales_order_packings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_line_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->string('package_reference', 120)->nullable();
            $table->foreignId('packed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('sales_fulfillment_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_fulfillment_id')->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_fulfillment_attachments');
        Schema::dropIfExists('sales_order_packings');
        Schema::table('sales_fulfillments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_recorded_by');
            $table->dropColumn(['delivery_status', 'delivered_at', 'received_by_name', 'delivery_note']);
        });
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->dropColumn('packed_quantity'));
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('shipping_address_id');
            $table->dropColumn(['shipping_address_snapshot', 'collect_on_delivery', 'cancellation_reason', 'cancelled_at']);
        });
    }
};
