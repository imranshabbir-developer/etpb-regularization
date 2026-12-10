<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quick intake requests.
 *
 * An applicant may send only their particulars (step 1 of the guided form) to
 * the district office. The Dealing Assistant or District Officer then calls
 * them and completes the remaining steps, at which point the request becomes a
 * numbered application. Kept apart from `applications` because an application
 * always has a property, possession particulars and a district-coded number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_requests', function (Blueprint $t) {
            $t->id();
            $t->string('reference_no', 60)->unique();      // ETPB/{DISTRICT}/REQ/{YYYY}/{SEQ}
            $t->foreignId('applicant_id')->constrained('applicants')->restrictOnDelete();
            $t->foreignId('district_id')->constrained('districts')->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // NEW → CONTACTED → CONVERTED, or CLOSED at any point before conversion.
            $t->string('status', 20)->default('NEW')->index();
            $t->foreignId('application_id')->nullable()->constrained('applications')->nullOnDelete();

            $t->timestamp('contacted_at')->nullable();
            $t->unsignedBigInteger('contacted_by')->nullable();
            $t->text('officer_remarks')->nullable();
            $t->timestamp('converted_at')->nullable();
            $t->unsignedBigInteger('converted_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->text('closed_reason')->nullable();

            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['district_id', 'status'], 'idx_intake_district_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_requests');
    }
};
