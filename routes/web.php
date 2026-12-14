<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginPageController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientInfoTemplateController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentCatalogController;
use App\Http\Controllers\EnquiryClientInfoPdfController;
use App\Http\Controllers\EnquiryController;
use App\Http\Controllers\FeeScheduleController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IndustryUnitController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\PortalEntryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserDirectoryController;
use App\Http\Controllers\WorkOrderController;
use App\Http\Controllers\WorkOrderFilingController;
use App\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

Route::get('/admin', [PortalEntryController::class, 'admin'])->name('admin.entry');
Route::get('/staff', [PortalEntryController::class, 'staff'])->name('staff.entry');
Route::redirect('/customer', '/customer/login');

$officeClients = function (): void {
    Route::middleware('permission:clients.manage')->group(function () {
        Route::get('clients/create', [ClientController::class, 'create'])->name('clients.create');
        Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('clients/{client}/edit', [ClientController::class, 'edit'])->name('clients.edit');
        Route::put('clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        Route::post('clients/{client}/status', [ClientController::class, 'status'])->name('clients.status');
        Route::get('clients/{client}/units/create', [IndustryUnitController::class, 'create'])->name('clients.units.create');
        Route::post('clients/{client}/units', [IndustryUnitController::class, 'store'])->name('clients.units.store');
        Route::get('clients/{client}/units/{unit}/edit', [IndustryUnitController::class, 'edit'])->name('clients.units.edit');
        Route::put('clients/{client}/units/{unit}', [IndustryUnitController::class, 'update'])->name('clients.units.update');
        Route::post('clients/{client}/units/{unit}/status', [IndustryUnitController::class, 'status'])->name('clients.units.status');
        Route::delete('clients', [ClientController::class, 'destroyMany'])->name('clients.destroy-many');
        Route::delete('clients/{client}', [ClientController::class, 'destroy'])->name('clients.destroy');
    });

    Route::middleware('permission:clients.view')->group(function () {
        Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
        Route::get('clients/search', [ClientController::class, 'search'])->name('clients.search');
        Route::get('clients/{client}/units-options', [IndustryUnitController::class, 'forClient'])->name('clients.units.options');
        Route::get('clients/{client}/units/{unit}', [IndustryUnitController::class, 'show'])->name('clients.units.show');
        Route::get('clients/{client}', [ClientController::class, 'show'])->name('clients.show');
    });

    Route::middleware('permission:agents.manage')->group(function () {
        Route::get('agents/create', [AgentController::class, 'create'])->name('agents.create');
        Route::post('agents', [AgentController::class, 'store'])->name('agents.store');
        Route::get('agents/{agent}/edit', [AgentController::class, 'edit'])->name('agents.edit');
        Route::put('agents/{agent}', [AgentController::class, 'update'])->name('agents.update');
        Route::post('agents/{agent}/status', [AgentController::class, 'status'])->name('agents.status');
        Route::delete('agents/{agent}', [AgentController::class, 'destroy'])->name('agents.destroy');
    });

    Route::middleware('permission:agents.view')->group(function () {
        Route::get('agents', [AgentController::class, 'index'])->name('agents.index');
        Route::get('agents/search', [AgentController::class, 'search'])->name('agents.search');
        Route::get('agents/{agent}', [AgentController::class, 'show'])->name('agents.show');
    });
};

$officeCatalog = function (): void {
    Route::middleware('permission:services.manage')->group(function () {
        Route::get('services/create', [ServiceController::class, 'create'])->name('services.create');
        Route::post('services', [ServiceController::class, 'store'])->name('services.store');
        Route::get('services/{service}/edit', [ServiceController::class, 'edit'])->name('services.edit');
        Route::put('services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::post('services/{service}/status', [ServiceController::class, 'status'])->name('services.status');

        Route::get('client-info-templates/create', [ClientInfoTemplateController::class, 'create'])->name('client-info-templates.create');
        Route::post('client-info-templates/preview', [ClientInfoTemplateController::class, 'previewDraft'])->name('client-info-templates.preview');
        Route::post('client-info-templates', [ClientInfoTemplateController::class, 'store'])->name('client-info-templates.store');
        Route::get('client-info-templates/{clientInfoTemplate}/edit', [ClientInfoTemplateController::class, 'edit'])->name('client-info-templates.edit');
        Route::put('client-info-templates/{clientInfoTemplate}', [ClientInfoTemplateController::class, 'update'])->name('client-info-templates.update');
        Route::post('client-info-templates/{clientInfoTemplate}/status', [ClientInfoTemplateController::class, 'status'])->name('client-info-templates.status');
    });

    Route::middleware('permission:services.view')->group(function () {
        Route::get('services', [ServiceController::class, 'index'])->name('services.index');
        Route::get('services/{service}', [ServiceController::class, 'show'])->name('services.show');

        Route::get('client-info-templates', [ClientInfoTemplateController::class, 'index'])->name('client-info-templates.index');
        Route::get('client-info-templates/{clientInfoTemplate}/preview', [ClientInfoTemplateController::class, 'previewSaved'])->name('client-info-templates.preview-saved');
        Route::get('client-info-templates/{clientInfoTemplate}', [ClientInfoTemplateController::class, 'show'])->name('client-info-templates.show');
    });

    Route::middleware('permission:fees.manage')->group(function () {
        Route::get('fees/create', [FeeScheduleController::class, 'create'])->name('fees.create');
        Route::post('fees', [FeeScheduleController::class, 'store'])->name('fees.store');
        Route::get('fees/{feeSchedule}/edit', [FeeScheduleController::class, 'edit'])->name('fees.edit');
        Route::put('fees/{feeSchedule}', [FeeScheduleController::class, 'update'])->name('fees.update');
        Route::post('fees/{feeSchedule}/status', [FeeScheduleController::class, 'status'])->name('fees.status');
    });

    Route::middleware('permission:fees.view')->group(function () {
        Route::get('fees', [FeeScheduleController::class, 'index'])->name('fees.index');
        Route::get('fees/{feeSchedule}', [FeeScheduleController::class, 'show'])->name('fees.show');
    });
};

$officeInvoices = function (): void {
    Route::middleware('permission:invoices.manage')->group(function () {
        Route::get('invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
        Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');
        Route::post('invoices/{invoice}/receipts', [ReceiptController::class, 'store'])->name('invoices.receipts.store');
        Route::delete('receipts/{receipt}', [ReceiptController::class, 'destroy'])->name('receipts.destroy');
    });

    Route::middleware('permission:invoices.view')->group(function () {
        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');
        Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
        Route::get('receipts/{receipt}', [ReceiptController::class, 'show'])->name('receipts.show');
    });
};

$officeFollowUps = function (): void {
    Route::middleware('permission:follow-ups.view')->group(function () {
        Route::get('follow-ups', [FollowUpController::class, 'index'])->name('follow-ups.index');
    });

    Route::middleware('permission:follow-ups.create')->group(function () {
        Route::post('follow-ups', [FollowUpController::class, 'store'])->name('follow-ups.store');
    });

    Route::middleware('permission:follow-ups.edit')->group(function () {
        Route::put('follow-ups/{followUp}', [FollowUpController::class, 'update'])->name('follow-ups.update');
    });

    Route::middleware('permission:follow-ups.complete')->group(function () {
        Route::post('follow-ups/{followUp}/status', [FollowUpController::class, 'status'])->name('follow-ups.status');
        Route::post('follow-ups/{followUp}/complete', [FollowUpController::class, 'complete'])->name('follow-ups.complete');
    });

    Route::middleware('permission:follow-ups.delete')->group(function () {
        Route::delete('follow-ups', [FollowUpController::class, 'destroyMany'])->name('follow-ups.destroy-many');
        Route::delete('follow-ups/{followUp}', [FollowUpController::class, 'destroy'])->name('follow-ups.destroy');
    });
};

$officeWork = function (): void {
    Route::middleware('permission:enquiries.manage')->group(function () {
        Route::get('enquiries/create', [EnquiryController::class, 'create'])->name('enquiries.create');
        Route::post('enquiries', [EnquiryController::class, 'store'])->name('enquiries.store');
        Route::get('enquiries/{enquiry}/edit', [EnquiryController::class, 'edit'])->name('enquiries.edit');
        Route::put('enquiries/{enquiry}', [EnquiryController::class, 'update'])->name('enquiries.update');
        Route::post('enquiries/{enquiry}/status', [EnquiryController::class, 'status'])->name('enquiries.status');
        Route::post('enquiries/{enquiry}/assignment', [EnquiryController::class, 'assign'])->name('enquiries.assign');
        Route::post('enquiries/{enquiry}/agent', [EnquiryController::class, 'agent'])->name('enquiries.agent.update');
        Route::post('enquiries/{enquiry}/follow-ups', [EnquiryController::class, 'followUp'])->name('enquiries.follow-ups.store');
        Route::put('enquiries/{enquiry}/client-info-pdf', [EnquiryClientInfoPdfController::class, 'update'])->name('enquiries.client-info-pdf.update');
        Route::post('enquiries/{enquiry}/client-info-pdf/preview', [EnquiryClientInfoPdfController::class, 'previewDraft'])->name('enquiries.client-info-pdf.preview-draft');
        Route::post('enquiries/{enquiry}/client-info-pdf/apply-template', [EnquiryClientInfoPdfController::class, 'applyTemplate'])->name('enquiries.client-info-pdf.apply');
        Route::post('enquiries/{enquiry}/client-info-pdf/reconcile-checklist', [EnquiryClientInfoPdfController::class, 'reconcileChecklist'])->name('enquiries.client-info-pdf.reconcile');
        Route::post('enquiries/{enquiry}/client-info-pdf/generate', [EnquiryClientInfoPdfController::class, 'generate'])->name('enquiries.client-info-pdf.generate');
        Route::delete('enquiries', [EnquiryController::class, 'destroyMany'])->name('enquiries.destroy-many');
        Route::delete('enquiries/{enquiry}', [EnquiryController::class, 'destroy'])->name('enquiries.destroy');
    });

    Route::middleware('permission:enquiries.view')->group(function () {
        Route::get('enquiries', [EnquiryController::class, 'index'])->name('enquiries.index');
        Route::get('enquiries/export/excel', [EnquiryController::class, 'exportExcel'])->name('enquiries.export.excel');
        Route::get('enquiries/export/pdf', [EnquiryController::class, 'exportPdf'])->name('enquiries.export.pdf');
        Route::get('enquiries/{enquiry}/client-info-pdf/preview', [EnquiryClientInfoPdfController::class, 'preview'])->name('enquiries.client-info-pdf.preview');
        Route::get('enquiries/{enquiry}/client-info-pdf/versions/{version}/download', [EnquiryClientInfoPdfController::class, 'downloadVersion'])->name('enquiries.client-info-pdf.versions.download');
        Route::get('enquiries/{enquiry}', [EnquiryController::class, 'show'])->name('enquiries.show');
    });

    Route::middleware('permission:work-orders.manage')->group(function () {
        Route::post('enquiries/{enquiry}/convert', [EnquiryController::class, 'convert'])->name('enquiries.convert');
        Route::get('work-orders/{workOrder}/edit', [WorkOrderController::class, 'edit'])->name('work-orders.edit');
        Route::put('work-orders/{workOrder}', [WorkOrderController::class, 'update'])->name('work-orders.update');
        Route::post('work-orders/{workOrder}/status', [WorkOrderController::class, 'status'])->name('work-orders.status');
        Route::post('work-orders/{workOrder}/assignment', [WorkOrderController::class, 'assign'])->name('work-orders.assign');
        Route::post('work-orders/{workOrder}/assign', [WorkOrderController::class, 'assign'])->name('work-orders.assignment');
        Route::post('work-orders/{workOrder}/workflow', [WorkOrderFilingController::class, 'initialize'])->name('work-orders.workflow.initialize');
        Route::post('work-orders/{workOrder}/stages', [WorkOrderFilingController::class, 'storeStage'])->name('work-orders.stages.store');
        Route::post('work-orders/{workOrder}/stages/{stage}/repeat', [WorkOrderFilingController::class, 'repeatStage'])->name('work-orders.stages.repeat');
        Route::post('work-orders/{workOrder}/stages/{stage}', [WorkOrderFilingController::class, 'stage'])->name('work-orders.stages.update');
        Route::delete('work-orders/{workOrder}/stages/{stage}', [WorkOrderFilingController::class, 'destroyStage'])->name('work-orders.stages.destroy');
        Route::delete('work-orders/{workOrder}/documents/{document}', [WorkOrderFilingController::class, 'removeDocument'])->name('work-orders.documents.remove');
        Route::post('work-orders/{workOrder}/tasks', [WorkOrderFilingController::class, 'storeTask'])->name('work-orders.tasks.store');
        Route::put('work-orders/{workOrder}/tasks/{task}', [WorkOrderFilingController::class, 'updateTask'])->name('work-orders.tasks.update');
        Route::delete('work-orders/{workOrder}/tasks/{task}', [WorkOrderFilingController::class, 'destroyTask'])->name('work-orders.tasks.destroy');
    });

    Route::middleware('permission:work-orders.view')->group(function () {
        Route::get('work-orders', [WorkOrderController::class, 'index'])->name('work-orders.index');
        Route::get('work-orders/{workOrder}', [WorkOrderController::class, 'show'])->name('work-orders.show');
    });

    Route::middleware('permission:documents.view')->group(function () {
        Route::get('document-files/{version}', [WorkOrderFilingController::class, 'download'])->name('documents.download');
        Route::get('work-orders/{workOrder}/documents/{document}/versions/{version}/download', [WorkOrderFilingController::class, 'downloadWorkOrderVersion'])->name('work-orders.documents.versions.download');
    });

    Route::middleware('permission:documents.collect')->group(function () {
        Route::post('work-orders/{workOrder}/documents', [WorkOrderFilingController::class, 'addDocument'])->name('work-orders.documents.store');
        Route::post('work-orders/{workOrder}/documents/{document}/collection', [WorkOrderFilingController::class, 'collect'])->name('work-orders.documents.collect');
    });

    Route::middleware('permission:documents.verify')->group(function () {
        Route::post('work-orders/{workOrder}/documents/{document}/review', [WorkOrderFilingController::class, 'review'])->name('work-orders.documents.review');
    });
};

$officeFiling = function (): void {
    Route::middleware('permission:documents.manage')->group(function () {
        Route::get('documents/categories/create', [DocumentCatalogController::class, 'createCategory'])->name('documents.categories.create');
        Route::post('documents/categories', [DocumentCatalogController::class, 'storeCategory'])->name('documents.categories.store');
        Route::get('documents/categories/{category}/edit', [DocumentCatalogController::class, 'editCategory'])->name('documents.categories.edit');
        Route::put('documents/categories/{category}', [DocumentCatalogController::class, 'updateCategory'])->name('documents.categories.update');
        Route::delete('documents/categories/{category}', [DocumentCatalogController::class, 'destroyCategory'])->name('documents.categories.destroy');
        Route::get('documents/create', [DocumentCatalogController::class, 'createDocument'])->name('documents.create');
        Route::post('documents', [DocumentCatalogController::class, 'storeDocument'])->name('documents.store');
        Route::get('documents/{document}/edit', [DocumentCatalogController::class, 'editDocument'])->name('documents.edit');
        Route::put('documents/{document}', [DocumentCatalogController::class, 'updateDocument'])->name('documents.update');
        Route::delete('documents/{document}', [DocumentCatalogController::class, 'destroyDocument'])->name('documents.destroy');
    });

    Route::middleware('permission:documents.view')->group(function () {
        Route::get('documents', [DocumentCatalogController::class, 'index'])->name('documents.index');
    });

    Route::middleware('permission:workflows.manage')->group(function () {
        Route::get('workflows/create', [WorkflowController::class, 'create'])->name('workflows.create');
        Route::post('workflows', [WorkflowController::class, 'store'])->name('workflows.store');
        Route::put('workflows/{workflow}', [WorkflowController::class, 'update'])->name('workflows.update');
        Route::post('workflows/{workflow}/stages', [WorkflowController::class, 'storeStage'])->name('workflows.stages.store');
        Route::put('workflows/{workflow}/stages/{stage}', [WorkflowController::class, 'updateStage'])->name('workflows.stages.update');
        Route::delete('workflows/{workflow}/stages/{stage}', [WorkflowController::class, 'destroyStage'])->name('workflows.stages.destroy');
        Route::post('workflows/{workflow}/reorder', [WorkflowController::class, 'reorder'])->name('workflows.reorder');
    });

    Route::middleware('permission:workflows.view')->group(function () {
        Route::get('workflows', [WorkflowController::class, 'index'])->name('workflows.index');
        Route::get('workflows/{workflow}', [WorkflowController::class, 'show'])->name('workflows.show');
    });
};

Route::prefix('admin')->name('admin.')->group(function () use ($officeClients, $officeCatalog, $officeWork, $officeInvoices, $officeFollowUps, $officeFiling) {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [LoginPageController::class, 'admin'])->name('login');
    });

    Route::middleware(['auth:admin', 'portal:admin'])->group(function () use ($officeClients, $officeCatalog, $officeWork, $officeInvoices, $officeFollowUps, $officeFiling) {
        Route::post('logout', LogoutController::class)->name('logout');
        Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('search', [SearchController::class, 'index'])->name('search');
        Route::middleware('permission:users.manage')->group(function () {
            Route::get('users/create', [UserDirectoryController::class, 'create'])->name('users.create');
            Route::post('users', [UserDirectoryController::class, 'store'])->name('users.store');
            Route::get('users/{user}/edit', [UserDirectoryController::class, 'edit'])->name('users.edit');
            Route::put('users/{user}', [UserDirectoryController::class, 'update'])->name('users.update');
        });
        Route::get('users', [UserDirectoryController::class, 'index'])->middleware('permission:users.view')->name('users.index');
        Route::get('settings', [SettingsController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
        Route::get('settings/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view')->name('settings.audit-logs');
        $officeClients();
        $officeCatalog();
        $officeWork();
        $officeFollowUps();
        $officeInvoices();
        $officeFiling();
    });
});

Route::prefix('staff')->name('staff.')->group(function () use ($officeClients, $officeCatalog, $officeWork, $officeInvoices, $officeFollowUps, $officeFiling) {
    Route::middleware('guest:staff')->group(function () {
        Route::get('login', [LoginPageController::class, 'staff'])->name('login');
    });

    Route::middleware(['auth:staff', 'portal:staff'])->group(function () use ($officeClients, $officeCatalog, $officeWork, $officeInvoices, $officeFollowUps, $officeFiling) {
        Route::post('logout', LogoutController::class)->name('logout');
        Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('search', [SearchController::class, 'index'])->name('search');
        $officeClients();
        $officeCatalog();
        $officeWork();
        $officeFollowUps();
        $officeInvoices();
        $officeFiling();
    });
});

Route::prefix('customer')->name('customer.')->group(function () {
    Route::get('login', [CustomerPortalController::class, 'show'])->name('login');
    Route::get('dashboard', [CustomerPortalController::class, 'show'])->name('dashboard');
});
