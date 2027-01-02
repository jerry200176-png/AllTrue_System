<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 2): cross-campus billing/contract corrections, student identity bridges, binding conflicts, and manual sessions.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ContractAmendmentController;
use App\Http\Controllers\StudentClassController;
use App\Http\Controllers\StudentIdentityController;

// Cross-campus student identity bridge: explicit two-campus authorization only.
Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
    // Agreed-fee correction (S1): default-off; controller 404 when flag false; service 503 without extension schema.
    Route::post('student-classes/{studentClass}/agreed-fee-correction/preview', [\App\Http\Controllers\AgreedFeeCorrectionController::class, 'preview']);
    Route::post('student-classes/{studentClass}/agreed-fee-correction/apply', [\App\Http\Controllers\AgreedFeeCorrectionController::class, 'apply']);
    // Step 2 更正帳單: off unless the bill's campus is in billing.bill_correction_campus_ids.
    Route::post('invoices/{invoice}/correction/preview', [\App\Http\Controllers\BillCorrectionController::class, 'preview'])->whereNumber('invoice');
    Route::post('invoices/{invoice}/correction/apply', [\App\Http\Controllers\BillCorrectionController::class, 'apply'])->whereNumber('invoice');
    Route::post('student-classes/{studentClass}/billing-correction', [StudentClassController::class, 'billingCorrection']);
    Route::post('student-classes/{studentClass}/start-date', [\App\Http\Controllers\StudentClassStartDateController::class, 'correct']);
    Route::post('student-classes/{studentClass}/start-date/undo', [\App\Http\Controllers\StudentClassStartDateController::class, 'undo'])->middleware('super_admin');
    Route::post('student-classes/{studentClass}/payment-review/check', [StudentClassController::class, 'paymentReviewCheck']);
    Route::get('student-classes/{studentClass}/refund/preview', [\App\Http\Controllers\BillingRefundController::class, 'preview']);
    Route::post('student-classes/{studentClass}/refund', [\App\Http\Controllers\BillingRefundController::class, 'refund']);
    Route::post('student-classes/{studentClass}/contract-amendment/preview', [ContractAmendmentController::class, 'preview']);
    Route::post('student-classes/{studentClass}/contract-amendment', [ContractAmendmentController::class, 'execute']);
    Route::get('student-classes/{studentClass}/contract-amendment/price', [ContractAmendmentController::class, 'priceOptions']);
    Route::post('student-classes/{studentClass}/contract-amendment/price', [ContractAmendmentController::class, 'changePrice']);
    Route::post('student-classes/{studentClass}/contract-amendment/lesson/preview', [ContractAmendmentController::class, 'previewLesson']);
    Route::post('student-classes/{studentClass}/contract-amendment/lesson', [ContractAmendmentController::class, 'executeLesson']);
    Route::post('student-classes/{studentClass}/contract-amendment/revert/preview', [ContractAmendmentController::class, 'revertPreview']);
    Route::post('student-classes/{studentClass}/contract-amendment/revert', [ContractAmendmentController::class, 'revert']);
    Route::post('student-classes/{studentClass}/charge-correction', [StudentClassController::class, 'chargeCorrection']);
    Route::post('student-classes/{studentClass}/split-contract/preview', [StudentClassController::class, 'splitContractPreview']);
    Route::post('student-classes/{studentClass}/monthly-contract-correction/preview', [\App\Http\Controllers\MonthlyContractCorrectionController::class, 'preview']);
    Route::post('student-classes/{studentClass}/monthly-accounting-correction/preview', [\App\Http\Controllers\MonthlyContractCorrectionController::class, 'accountingPreview']);
    Route::post('student-classes/{studentClass}/split-contract', [StudentClassController::class, 'splitContract']);
    Route::post('student-classes/{studentClass}/sibling-transfer', [\App\Http\Controllers\SiblingContractTransferController::class, 'store']);
    Route::get('student-classes/{studentClass}/subject-credit-transfer', [\App\Http\Controllers\SubjectCreditTransferController::class, 'index'])->middleware('throttle:60,1');
    Route::post('student-classes/{studentClass}/subject-credit-transfer/preview', [\App\Http\Controllers\SubjectCreditTransferController::class, 'preview'])->middleware('throttle:20,1');
    Route::post('student-classes/{studentClass}/subject-credit-transfer', [\App\Http\Controllers\SubjectCreditTransferController::class, 'apply'])->middleware('throttle:10,1');
    Route::post('student-classes/{studentClass}/subject-credit-transfer/{transferId}/reverse', [\App\Http\Controllers\SubjectCreditTransferController::class, 'reverse'])->whereNumber('transferId')->middleware('throttle:10,1');
    Route::post('student-classes/{studentClass}/recover-transfer-sessions', [StudentClassController::class, 'recoverAndTransferSessions']);
    Route::get('student-identities', [StudentIdentityController::class, 'index']);
    Route::post('student-identities/link', [StudentIdentityController::class, 'link']);
    Route::delete('student-identities/members/{studentId}', [StudentIdentityController::class, 'unlink']);
    Route::put('student-identities/{groupId}/access', [StudentIdentityController::class, 'access']);
    Route::get('student-identities/{groupId}/audit', [StudentIdentityController::class, 'audit']);
});

// Cross-campus LINE binding conflicts (P2-2): directors are campus-scoped.
Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('bindings/conflicts', [\App\Http\Controllers\BindingConflictController::class, 'index']);
    Route::post('bindings/conflicts/{id}/resolve', [\App\Http\Controllers\BindingConflictController::class, 'resolve'])->whereNumber('id');
});

Route::middleware(['role:director,admin,super_admin', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
    Route::post('student-classes/{studentClass}/continue-tutoring', [StudentClassController::class, 'continueTutoring']);
    Route::post('student-classes/{studentClass}/manual-sessions/check', [StudentClassController::class, 'checkManualSession']);
    Route::post('student-classes/{studentClass}/manual-sessions', [StudentClassController::class, 'createManualSession']);
    Route::post('course-packages/{id}/manual-sessions/batch-check', [\App\Http\Controllers\PackageSessionBatchController::class, 'check'])->whereNumber('id');
    Route::post('course-packages/{id}/manual-sessions/batch', [\App\Http\Controllers\PackageSessionBatchController::class, 'store'])->whereNumber('id');
});
