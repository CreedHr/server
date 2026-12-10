<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SaaS subscriptions & billing (India):
 *  - plans: quarterly price, enterprise ("contact sales") plans, display order
 *  - billing_profiles: each company's GST details for invoices
 *  - invoices: GST tax invoices for every paid / approved plan order
 *  - plan_orders: the subscription period an order covers and its invoice
 *  - renewal_notices: reminders already sent (so each one goes out once)
 *  - company_domains: client custom domains with DNS verification
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            if (! Schema::hasColumn('plans', 'quarterly_price')) {
                $t->decimal('quarterly_price', 12, 2)->nullable()->after('price');
            }
            if (! Schema::hasColumn('plans', 'is_enterprise')) {
                $t->boolean('is_enterprise')->default(false);
            }
            if (! Schema::hasColumn('plans', 'sort_order')) {
                $t->integer('sort_order')->default(0);
            }
        });

        if (! Schema::hasTable('billing_profiles')) {
            Schema::create('billing_profiles', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->unique();
                $t->string('legal_name')->nullable();
                $t->string('gstin', 15)->nullable();
                $t->string('pan', 10)->nullable();
                $t->string('address')->nullable();
                $t->string('city', 100)->nullable();
                $t->string('state_code', 2)->nullable();
                $t->string('pincode', 6)->nullable();
                $t->string('billing_email')->nullable();
                $t->string('phone', 20)->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('invoices')) {
            Schema::create('invoices', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('plan_order_id')->nullable()->unique();
                $t->string('number', 40)->unique();
                $t->string('fy', 7);
                $t->unsignedInteger('sequence');
                $t->date('invoice_date');
                $t->date('period_start')->nullable();
                $t->date('period_end')->nullable();
                $t->string('plan_name')->nullable();
                $t->string('billing_cycle', 20)->nullable();
                $t->json('seller');
                $t->json('buyer');
                $t->string('place_of_supply', 2)->nullable();
                $t->string('sac', 10)->default('998314');
                $t->decimal('gst_rate', 5, 2)->default(18);
                $t->decimal('discount', 12, 2)->default(0);
                $t->decimal('taxable_value', 12, 2);
                $t->decimal('cgst', 12, 2)->default(0);
                $t->decimal('sgst', 12, 2)->default(0);
                $t->decimal('igst', 12, 2)->default(0);
                $t->decimal('total', 12, 2);
                $t->string('currency', 3)->default('INR');
                $t->string('payment_method', 50)->nullable();
                $t->string('payment_reference')->nullable();
                $t->string('status', 20)->default('paid');
                $t->timestamps();
                $t->unique(['fy', 'sequence']);
            });
        }

        Schema::table('plan_orders', function (Blueprint $t) {
            if (! Schema::hasColumn('plan_orders', 'period_start')) {
                $t->date('period_start')->nullable();
                $t->date('period_end')->nullable();
            }
            if (! Schema::hasColumn('plan_orders', 'invoice_id')) {
                $t->unsignedBigInteger('invoice_id')->nullable();
            }
        });

        if (! Schema::hasTable('renewal_notices')) {
            Schema::create('renewal_notices', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->date('expires_on');
                $t->string('kind', 20);   // e.g. 7d, 3d, 1d, expired, downgraded
                $t->timestamp('sent_at');
                $t->unique(['company_id', 'expires_on', 'kind']);
            });
        }

        if (! Schema::hasTable('company_domains')) {
            Schema::create('company_domains', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->unique();
                $t->string('domain')->unique();
                $t->string('verify_token', 64);
                $t->timestamp('verified_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_domains');
        Schema::dropIfExists('renewal_notices');
        Schema::table('plan_orders', function (Blueprint $t) {
            foreach (['period_start', 'period_end', 'invoice_id'] as $c) {
                if (Schema::hasColumn('plan_orders', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('billing_profiles');
        Schema::table('plans', function (Blueprint $t) {
            foreach (['quarterly_price', 'is_enterprise', 'sort_order'] as $c) {
                if (Schema::hasColumn('plans', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
