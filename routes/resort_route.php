<?php


/** Routes without login ***/
Route::prefix('resort')->namespace('Resort')->group(function () {
  Route::get('/',  ['App\Http\Controllers\Resorts\ResortLoginController','showLoginForm'])->name('resort.loginindex');
  Route::post('/do-login', ['App\Http\Controllers\Resorts\ResortLoginController','login'])->middleware('throttle:resort-login')->name('resort.login');
  Route::get('/access-deined',  ['App\Http\Controllers\Resorts\ResortLoginController','AccessDeined'])->name('resort.AccessDeined');


  Route::get('/request-password', ['App\Http\Controllers\Resorts\ResortforgotPasswordController','requestPassword'])->name('resort.password.request');
  Route::post('/request-password-submit', ['App\Http\Controllers\Resorts\ResortforgotPasswordController','requestPasswordSubmit'])->middleware('throttle:resort-password-reset')->name('resort.password.request-submit');
  Route::get('/reset-password/{token}', ['App\Http\Controllers\Resorts\ResortforgotPasswordController','resetPassword'])->name('resort.password.reset');
  Route::post('/reset-password-submit', ['App\Http\Controllers\Resorts\ResortforgotPasswordController','resetPasswordSubmit'])->middleware('throttle:resort-password-reset')->name('resort.password.reset-submit');
  // Temporary clinic doctor: set-password link from the account email (the account itself is mobile-app-only).
  Route::get('/clinic-doctor/set-password/{token}', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorSetPasswordController::class, 'show'])->name('resort.clinic-doctor.set-password');
  Route::post('/clinic-doctor/set-password', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorSetPasswordController::class, 'submit'])->middleware('throttle:resort-password-reset')->name('resort.clinic-doctor.set-password.submit');
  Route::get('/permission-denied', ['App\Http\Controllers\Resorts\ResortLoginController','permissionDenied'])->name('resort.permission.denied');

  Route::get('/applicant-form/{id?}', ['App\Http\Controllers\Resorts\ApplicantController','showapplicantForm'])->name('resort.applicantForm');

  //save session draft data for each step
  Route::post('/applicant-form/save-draft', ['App\Http\Controllers\Resorts\ApplicantController','saveDraft'])->middleware('throttle:applicant-form-step')->name('save.applicantinfo.draft');
  Route::post('/applicant-form/get-draft', ['App\Http\Controllers\Resorts\ApplicantController', 'getDraftStepData'])->middleware('throttle:applicant-form-step')->name('get.applicantinfo.draft');

  Route::post('/applicant_form/store', ['App\Http\Controllers\Resorts\ApplicantController','applicant_formStore'])->middleware('throttle:applicant-form-submit')->name('resort.applicantFormstore');

  // AI CV auto-fill: applicant uploads their CV → we parse it via the
  // FastAPI service and return structured fields the front-end can
  // pre-populate (first/last name, email, phone, dob, country, work +
  // education arrays). Public route — same auth posture as the form
  // itself (applicant fills it without logging in).
  Route::post('/applicant-form/cv-extract', ['App\Http\Controllers\Resorts\ApplicantController','extractCv'])->middleware('throttle:applicant-form-heavy')->name('resort.applicant.cvExtract');

  Route::post('/applicant_temp/video-remove', ['App\Http\Controllers\Resorts\ApplicantController','applicant_tempVideoremove'])->middleware('throttle:applicant-form-step')->name('resort.applicant_tempVideoremove');

  Route::post('/applicant_temp/video-store', ['App\Http\Controllers\Resorts\ApplicantController','applicant_tempVideoStore'])->middleware('throttle:applicant-form-heavy')->name('resort.applicant_tempVideoStore');
  // Public token links (interview, offer, contract, consent, availability): rate-limited per IP (audit run-4).
  Route::middleware('throttle:30,1')->group(function () {
    // Interview Invitation - Public (no auth)
    Route::get('/interview-invitation/{token}', ['App\Http\Controllers\Resorts\InterviewInvitationController','show'])->name('resort.interview.invitation.show');
    Route::post('/interview-invitation/{token}/accept', ['App\Http\Controllers\Resorts\InterviewInvitationController','accept'])->name('resort.interview.invitation.accept');
    Route::post('/interview-invitation/{token}/reject', ['App\Http\Controllers\Resorts\InterviewInvitationController','reject'])->name('resort.interview.invitation.reject');

    // Offer Letter - Public (no auth)
    Route::get('/offer-letter/{token}', ['App\Http\Controllers\Resorts\OfferLetterResponseController','show'])->name('resort.offer.letter.show');
    Route::post('/offer-letter/{token}/accept', ['App\Http\Controllers\Resorts\OfferLetterResponseController','accept'])->name('resort.offer.letter.accept');
    Route::post('/offer-letter/{token}/reject', ['App\Http\Controllers\Resorts\OfferLetterResponseController','reject'])->name('resort.offer.letter.reject');
    Route::get('/offer-letter/{token}/download', ['App\Http\Controllers\Resorts\OfferLetterResponseController','download'])->name('resort.offer.letter.download');

    // Contract - Public (no auth)
    Route::get('/contract/{token}', ['App\Http\Controllers\Resorts\ContractResponseController','show'])->name('resort.contract.show');
    Route::post('/contract/{token}/accept', ['App\Http\Controllers\Resorts\ContractResponseController','accept'])->name('resort.contract.accept');
    Route::post('/contract/{token}/reject', ['App\Http\Controllers\Resorts\ContractResponseController','reject'])->name('resort.contract.reject');
    Route::get('/contract/{token}/download', ['App\Http\Controllers\Resorts\ContractResponseController','download'])->name('resort.contract.download');

    // Consent - Public (no auth)
    Route::get('/consent/{token}', ['App\Http\Controllers\Resorts\ConsentResponseController','show'])->name('resort.consent.show');
    Route::post('/consent/{token}/approve', ['App\Http\Controllers\Resorts\ConsentResponseController','approve'])->name('resort.consent.approve');
    Route::post('/consent/{token}/reject', ['App\Http\Controllers\Resorts\ConsentResponseController','reject'])->name('resort.consent.reject');

    // Availability - Public (no auth)
    Route::get('/availability/{token}', ['App\Http\Controllers\Resorts\AvailabilityResponseController','show'])->name('resort.availability.show');
    Route::post('/availability/{token}/available', ['App\Http\Controllers\Resorts\AvailabilityResponseController','available'])->name('resort.availability.available');
    Route::post('/availability/{token}/unavailable', ['App\Http\Controllers\Resorts\AvailabilityResponseController','unavailable'])->name('resort.availability.unavailable');
  });
});

/*** Admin Authenticated Routes ***/
Route::prefix('resort')->middleware(['auth:resort-admin','account.active','forcePasswordChange:resort','revalidate','checkResortPermission','applyResortSmtp'])->namespace('Resorts')->group(function () {

    /*** Logout ***/
    Route::get( '/logout', ['App\Http\Controllers\Resorts\ResortLoginController','logout'] )->name('resort.logout');

    /*** Wisdom AI chatbot — reachable by any logged-in user, but
     *   WisdomAccess::tier() lets only the HR department's EXCOM and HOD in
     *   (everyone else gets 403).
     *   Page-permission middleware is skipped (these are widget endpoints,
     *   not menu pages). ***/
    Route::withoutMiddleware('checkResortPermission')->group(function () {
        Route::post('/wisdom-ai/chat', [\App\Http\Controllers\Resorts\WisdomChatController::class, 'chat'])->middleware('throttle:wisdom-chat')->name('resort.wisdom.chat');
        Route::get('/wisdom-ai/history', [\App\Http\Controllers\Resorts\WisdomChatController::class, 'history'])->name('resort.wisdom.history');
        Route::post('/wisdom-ai/clear', [\App\Http\Controllers\Resorts\WisdomChatController::class, 'clear'])->name('resort.wisdom.clear');
        // Encrypted applicant photos on lists (Common::GetApplicantAWSFile builds the link; no menu page of its own).
        Route::get('/file-photo', [\App\Http\Controllers\Resorts\FileManagment\FileDownloadController::class, 'photo'])->name('files.photo');
    });

    /*** Notifications ***/
    Route::middleware('redirectIfNotCorrect.dashboard')->group(function () {
      Route::get('workforce-planning/hr-dashboard', 'WorkforcePlanningDashboardController@hr_dashboard')->name('resort.workforceplan.dashboard');
      Route::get('workforce-planning/hod-dashboard', 'WorkforcePlanningDashboardController@hod_dashboard')->name('resort.workforceplan.hoddashboard');
      Route::get('workforce-planning/admin-dashboard', 'WorkforcePlanningDashboardController@admin_dashboard')->name('resort.workforceplan.resortadmindashboard');

        // Talent Acquisition
        Route::get('talent-acquisition/hr-dashboard', 'TalentAcquisitionDashboardController@hr_dashboard')->name('resort.recruitement.hrdashboard');
        Route::get('talent-acquisition/hod-dashboard', 'TalentAcquisitionDashboardController@hod_dashboard')->name('resort.recruitement.hoddashboard');
        Route::get('talent-acquisition/admin-dashboard', 'TalentAcquisitionDashboardController@admin_dashboard')->name('resort.recruitement.admindashboard');
        Route::post('talent-acquisition/get/position-wise-top-applicants', 'TalentAcquisitionDashboardController@getTopCountriesPositionData')->name('resort.ta.GePositionWiseTopAppliants');



        //   Time and Attandance
        Route::get('time-and-attendance/hr-dashboard', 'TimeandAttendanceDashboardController@HrDashobard')->name('resort.timeandattendance.dashboard');
        Route::get('time-and-attendance/hod-dashboard', 'TimeandAttendanceDashboardController@hod_dashboard')->name('resort.timeandattendance.hoddashboard');
        Route::get('time-and-attendance/admin-dashboard', 'TimeandAttendanceDashboardController@admin_dashboard')->name('resort.timeandattendance.admindashboard');

        //Leave Module
        Route::get('leave/hr-dashboard', 'Leave\DashboardController@HR_Dashobard')->name('leave.dashboard');
        Route::get('leave/hod-dashboard', 'Leave\DashboardController@hod_dashboard')->name('leave.hoddashboard');
        Route::get('leave/admin-dashboard', 'Leave\DashboardController@admin_dashboard')->name('leave.admindashboard');


         //Accommodation Module
         Route::get('accommodation/hr-dashboard', 'Accommodation\AccommodationDashboardController@HR_Dashobard')->name('resort.accommodation.dashboard');
         Route::get('accommodation/hod-dashboard', 'Accommodation\AccommodationDashboardController@Hod_dashboard')->name('resort.accommodation.hoddashboard');
         Route::get('accommodation/admin-dashboard', 'Accommodation\AccommodationDashboardController@Admin_dashboard')->name('resort.accommodation.admindashboard');
         Route::get('accommodation/release-decisions', 'Accommodation\ReleaseDecisionController@index')->name('resort.accommodation.release-decisions');
         Route::post('accommodation/release-decisions/{id}', 'Accommodation\ReleaseDecisionController@decide')->name('resort.accommodation.release-decisions.decide');

         //Payroll Module
         Route::get('payroll/hr-dashboard', 'Payroll\DashboardController@HR_Dashobard')->name('payroll.dashboard');
         // There is no separate admin payroll dashboard — the master admin gets the same one (same payroll.access gate).
         Route::get('payroll/admin-dashboard', 'Payroll\DashboardController@HR_Dashobard')->name('payroll.admindashboard');
         Route::get('payroll/drafts', 'Payroll\DashboardController@draftsList')->name('payroll.drafts.list');
         // Read-only "how is this calculated" breakdown for the Estimated Payroll card — no writes.
         Route::get('payroll/dashboard/estimate-breakdown', 'Payroll\DashboardController@estimateBreakdownJson')->name('payroll.dashboard.estimate-breakdown');
         Route::get('payroll/dashboard/estimate-activity', 'Payroll\DashboardController@estimateActivityJson')->name('payroll.dashboard.estimate-activity');
         //Performance Module
         // (performance/hr-dashboard removed: an unused second URL for Performance.Hrdashboard that skipped its page check)
         // (performance/hod-dashboard: registered once, in the Performance block below — a second copy here was overwritten
         //  by it and made the route name duplicate, which breaks route:cache)
         Route::get('performance/admin-dashboard', 'Performance\PerformanceDashboardController@Admin_dashboard')->name('Performance.admindashboard');


         //Learning Module
         Route::get('learning/hr-dashboard', 'Learning\DashboardController@HR_Dashobard')->name('learning.hr.dashboard');
         Route::get('learning/hod-dashboard', 'Learning\DashboardController@hod_dashboard')->name('learning.hod.dashboard');
         Route::get('learning/admin-dashboard', 'Learning\DashboardController@admin_dashboard')->name('learning.admin.dashboard');
         Route::get('learning/manager-dashboard', 'Learning\DashboardController@manager_dashboard')->name('learning.manager.dashboard');
         Route::get('learning/compulsory-pending', 'Learning\DashboardController@teamCompulsoryPendingAll')->name('learning.compulsory.pending');
         Route::get('learning/manager-dashboard/onboarding-chart-data', 'Learning\DashboardController@onboardingChartData')->name('learning.manager.onboarding.chart');


        //  GrievanceAndDisciplinery

         Route::get('grievance-and-disciplinary/hr-dashboard', 'GrievanceAndDisciplinery\DashboardController@HR_Dashobard')->name('GrievanceAndDisciplinery.Hrdashboard');
         Route::get('grievance-and-disciplinary/admin-dashboard', 'GrievanceAndDisciplinery\DashboardController@Admin_dashboard')->name('GrievanceAndDisciplinery.Admindashboard');

        //  Survey
         Route::get('survey/hr-dashboard', 'Survey\DashboardController@HR_Dashobard')->name('Survey.hr.dashboard');
         Route::get('survey/admin-dashboard', 'Survey\DashboardController@Admin_Dashobard')->name('Survey.Admindashboard');



        //  Visa
         Route::get('visa/admin-dashboard', 'Visa\DashboardController@Admin_Dashobard')->name('visa.Admindashboard');
         Route::get('visa/hr-dashboard', 'Visa\DashboardController@HR_Dashobard')->name('visa.hr.dashboard');


        // File Management

         Route::get('file-managment/admin-dashboard', 'FileManagment\DashboardController@Admin_Dashobard')->name('FileManagment.Admindashboard');
         Route::get('file-managment/hr-dashboard', 'FileManagment\DashboardController@HR_Dashobard')->name('FileManagment.hr.dashboard');



          //Incident Module
          Route::get('incident/hr-dashboard', 'Incident\DashboardController@HR_Dashobard')->name('incident.hr.dashboard');
          Route::get('incident/hod-dashboard', 'Incident\DashboardController@Hod_dashboard')->name('incident.hod.dashboard');
          Route::get('incident/admin-dashboard', 'Incident\DashboardController@Admin_dashboard')->name('incident.admin.dashboard');

            //People module
            Route::get('/people/dashboard', 'People\DashboardController@HR_Dashobard')->name('people.hr.dashboard');
            Route::get('/people/admin-dashboard', 'People\DashboardController@admin_dashboard')->name('people.admin.dashboard');

        Route::get('/master/hr-dashboard','MasterDashboardController@hr_dashboard')->name('resort.master.hr_dashboard');
        Route::get('/master/hod-dashboard','MasterDashboardController@hod_dashboard')->name('resort.master.hod_dashboard');
        Route::get('/master/gm-dashboard','MasterDashboardController@gm_dashboard')->name('resort.master.gm_dashboard');
        Route::get('/master/admin-dashboard','MasterDashboardController@admin_dashboard')->name('resort.master.admin_dashboard');
        // Leader master dashboard widgets (non-HR HOD / ExCom / GM) — JSON only.
        Route::get('/master/leader-roster', 'LeaderDashboardController@roster')->name('resort.master.leader_roster');
        Route::post('/master/leader-requests/{type}/{decision}', 'LeaderDashboardController@decide')
            ->whereIn('type', ['leave', 'overtime'])->whereIn('decision', ['approve', 'reject'])->name('resort.master.leader_request');

        // XCOM Dashboard Routes (reuse HOD dashboards with XCOM title)
        Route::get('workforce-planning/xcom-dashboard', 'WorkforcePlanningDashboardController@excom_dashboard')->name('resort.workforceplan.excomdashboard');
        Route::get('talent-acquisition/xcom-dashboard', 'TalentAcquisitionDashboardController@excom_dashboard')->name('resort.recruitement.excomdashboard');
        Route::get('time-and-attendance/xcom-dashboard', 'TimeandAttendanceDashboardController@excom_dashboard')->name('resort.timeandattendance.excomdashboard');
        Route::get('leave/xcom-dashboard', 'Leave\DashboardController@excom_dashboard')->name('leave.excomdashboard');
        Route::get('accommodation/xcom-dashboard', 'Accommodation\AccommodationDashboardController@excom_dashboard')->name('resort.accommodation.excomdashboard');
        Route::get('performance/xcom-dashboard', 'Performance\PerformanceDashboardController@excom_dashboard')->name('Performance.excomdashboard');
        Route::get('learning/xcom-dashboard', 'Learning\DashboardController@excom_dashboard')->name('learning.excom.dashboard');
        Route::get('grievance-and-disciplinary/xcom-dashboard', 'GrievanceAndDisciplinery\DashboardController@excom_dashboard')->name('GrievanceAndDisciplinery.excomdashboard');
        Route::get('incident/xcom-dashboard', 'Incident\DashboardController@excom_dashboard')->name('incident.excom.dashboard');
        Route::get('/master/xcom-dashboard','MasterDashboardController@excom_dashboard')->name('resort.master.excom_dashboard');

    });

    Route::get('/people/exit/clearance-staticstics', 'People\DashboardController@exitClearanceStaticstics')->name('people.exit-interview.staticstics');
    /** Filled position page */
    Route::get('/workforce-planning/filled-position', 'WorkforcePlanningDashboardController@filledpositions')->name('resort.workforceplan.filledpositions');
    // Listing all filled postions with DataTables
    Route::get('/workforce-planning/get-filled-positions', 'WorkforcePlanningDashboardController@get_filledpositions')->name('workforceplan.filledpositions.data');
    Route::get('/workforce-planning/employee/names', 'WorkforcePlanningDashboardController@getEmployeeNames')->name('workforceplan.employee.names');
    Route::get( '/workforce-planning/get-positions', 'WorkforcePlanningDashboardController@getPositions')->name('resort.manning.positions');

    Route::get( '/workforce-planning/pending/department', 'WorkforcePlanningDashboardController@PendingDeartment')->name('resort.pendingDepartment');
    Route::post( '/workforce-planning/manning/budget-monthwise', 'WorkforcePlanningDashboardController@ManningBudgetMonthWise')->name('resort.ManningBudget.MonthWise');

    Route::get( '/user/profile', ['App\Http\Controllers\Resorts\ResortLoginController','ResortProfile'] )->name('resort.user.profile');
    Route::post('/admin-notifications/{id}/dismiss', 'AdminBroadcastNotificationController@dismiss')->name('resort.adminBroadcast.dismiss');
    Route::post( '/update/user/profile', ['App\Http\Controllers\Resorts\ResortLoginController','UpdateResortProfile'] )->name('resort.Updateuser.profile');
    Route::post( '/profile/signature/preview', ['App\Http\Controllers\Resorts\ResortLoginController','signaturePreview'] )->name('resort.profile.signature.preview');
    Route::post( '/profile/signature/confirm', ['App\Http\Controllers\Resorts\ResortLoginController','signatureConfirm'] )->name('resort.profile.signature.confirm');
    // F8: the shared e-signature "Accept" modal (resorts/partials/esign-modal) records into the acknowledgement ledger.
    Route::post('/acknowledgements', 'AcknowledgementController@store')->name('resort.acknowledgements.store');
    // Client CR item 5: Documents to sign (policies, do's & don'ts) + inline policy-file preview for the Accept modal.
    Route::get('/acknowledgements', 'AcknowledgementController@index')->name('resort.acknowledgements.index');
    Route::get('/acknowledgements/file/{id}', 'AcknowledgementController@file')->whereNumber('id')->name('resort.acknowledgements.file');
    // Wave D: Settings › Policies & Rules (policy values + lineage, simulator, advanced rules, labels).
    Route::get('/settings/policy-tools', 'Settings\PolicyToolsController@index')->name('resort.policy-tools.index');
    Route::post('/settings/policy-tools/values', 'Settings\PolicyToolsController@saveValue')->name('resort.policy-tools.values.save');
    Route::delete('/settings/policy-tools/values/{id}', 'Settings\PolicyToolsController@deleteValue')->whereNumber('id')->name('resort.policy-tools.values.delete');
    Route::get('/settings/policy-tools/lineage', 'Settings\PolicyToolsController@lineage')->name('resort.policy-tools.lineage');
    Route::post('/settings/policy-tools/simulate', 'Settings\PolicyToolsController@simulate')->name('resort.policy-tools.simulate');
    Route::post('/settings/policy-tools/rules/{id?}', 'Settings\PolicyToolsController@saveRule')->whereNumber('id')->name('resort.policy-tools.rules.save');
    Route::delete('/settings/policy-tools/rules/{id}', 'Settings\PolicyToolsController@deleteRule')->whereNumber('id')->name('resort.policy-tools.rules.delete');
    Route::post('/settings/policy-tools/labels', 'Settings\PolicyToolsController@saveLabel')->name('resort.policy-tools.labels.save');
    Route::post( '/change/password', ['App\Http\Controllers\Resorts\ResortLoginController','changePassword'] )->name('resort.profile.changePassword');
    /***Manning page  */
    Route::get('/manning', 'ManningController@index')->name('resort.manning.index');
    Route::get('/manning/dropdown-data', 'ManningController@getDropdownData')->name('manning.dropdown.data');
    Route::get('/manning/rank-grade-mapping', 'ManningController@getRankGradeMapping')->name('manning.rank-grade-mapping');

    // Listing all divisions with DataTables
    Route::get('/manning/getdivisions', 'ManningController@get_divisions')->name('manning.divisions.data');
    // Store a new division
    Route::post('manning/storedivisions', 'ManningController@store_divisions')->name('manning.divisions.store');
    // Inline update for divisions
    Route::put('/manning/inlinedivisionupdate/{id?}', 'ManningController@inlineDivisionUpdate')->name('manning.divisions.inlineUpdate');
    // Delete a division
    Route::delete('manning/destroydivision/{id?}', 'ManningController@destroy_division')->name('manning.divisons.destroy');


    // Listing all departments with DataTables
    Route::get('/manning/getdepartments', 'ManningController@get_departments')->name('manning.departments.data');
    // Store a new department
    Route::post('manning/storedepartments', 'ManningController@store_departments')->name('manning.departments.store');
    // Inline update for department
    Route::put('/manning/inlinedepartmentupdate/{id?}', 'ManningController@inlineDepartmentUpdate')->name('manning.departments.inlineUpdate');
    // Delete a department
    Route::delete('manning/destroydepartment/{id?}', 'ManningController@destroy_department')->name('manning.departments.destroy');

    // Listing all sections with DataTables
    Route::get('/manning/getsections', 'ManningController@get_sections')->name('manning.sections.data');
    // Store a new sections
    Route::post('manning/storesections', 'ManningController@store_sections')->name('manning.sections.store');
    // Inline update for sections
    Route::post('/manning/inlinesectionupdate', 'ManningController@inlinesectionsUpdate')->name('manning.sections.inlineUpdate');
    // Delete a sections
    Route::delete('manning/destroysection/{id?}', 'ManningController@destroy_sections')->name('manning.sections.destroy');

    // Listing all positions with DataTables
    Route::get('/manning/getpositions', 'ManningController@get_positions')->name('manning.positions.data');
    // Store a new positions
    Route::post('manning/storepositions', 'ManningController@store_positions')->name('manning.positions.store');
    // Inline update for positions
    Route::put('/manning/inlinepositionupdate/{id?}', 'ManningController@inlinePositionUpdate')->name('manning.positions.inlineUpdate');
    // Delete a positions
    Route::delete('manning/destroyposition/{id?}', 'ManningController@destroy_position')->name('manning.positions.destroy');

    /*manning response */
    Route::post('/manning/responses', 'ManningResponseController@store')->name('manning.responses.store');
    Route::post('/manning/fetchemployees', 'ManningResponseController@fetchEmployees')->name('manning.fetch.employees');
    Route::post('/manning/fetch/currentyeardata', 'ManningResponseController@fetchCurrentYearData')->name('manning.fetch.currentYearData');
    Route::post('/manning/responses/saveDraft', 'ManningResponseController@saveDraft')->name('manning.responses.saveDraft');
    Route::get('/manning/responses/get-draft-data/{resortId}/{deptId}/{year}/{employmentType?}', 'ManningResponseController@getDraft')->name('manning.responses.getDraft');
    Route::get('/manning/responses/positions/{deptId}/{employmentType?}', 'ManningResponseController@getPositionsByCategory')->name('manning.responses.getPositionsByCategory');
    Route::get('/manning/responses/categories-with-data/{deptId}/{year}', 'ManningResponseController@getCategoriesWithData')->name('manning.responses.categoriesWithData');
    Route::post('/manning/responses/close-notification', 'ManningResponseController@closeManningRequestNotification')->name('manning.responses.closeNotification');
    Route::post( '/manning/responses/show/department/wise-budget-data', 'ManningResponseController@ShowDepartmentWiseBudgetData')->name('resort.department.wise.budget.data');
    Route::put( '/manning/responses/update-budget-data/{id?}', 'ManningResponseController@updateBudgetData')->name('resort.budget.update');
    Route::put( '/manning/responses/update-grand-total', 'ManningResponseController@updateParentTotal')->name('resort.budget.updateParentTotal');

    /** Budget **/
    Route::get( '/budget/view-manning','BudgetController@ViewManning')->name('resort.budget.manning');
    Route::get( '/budget/view-budget','BudgetController@ViewBudget')->name('resort.budget.viewbudget');

    // Hierarchical Budget API Routes
    Route::get('/budget/hierarchy/department', 'BudgetController@getDepartmentHierarchy')->name('resort.budget.hierarchy.department');
    Route::get('/budget/hierarchy/position/employees', 'BudgetController@getPositionEmployees')->name('resort.budget.hierarchy.position.employees');
    Route::get('/budget/hierarchy/employee/monthly', 'BudgetController@getEmployeeMonthlyData')->name('resort.budget.hierarchy.employee.monthly');
    Route::get('/budget/hierarchy/vacant/monthly', 'BudgetController@getVacantMonthlyData')->name('resort.budget.hierarchy.vacant.monthly');
    Route::get('/budget/hierarchy/all-totals', 'BudgetController@getAllBudgetTotals')->name('resort.budget.hierarchy.all-totals');
    Route::get('/budget/holiday-hours', 'BudgetController@getHolidayHoursForMonth')->name('resort.budget.holiday.hours');
    Route::post('/budget/hierarchy/employee/update', 'BudgetController@updateEmployeeMonthlyBudget')->name('resort.budget.hierarchy.employee.update');
    Route::post('/budget/hierarchy/vacant/update', 'BudgetController@updateVacantMonthlyBudget')->name('resort.budget.hierarchy.vacant.update');

    Route::get( '/budget/consolidated-budget','BudgetController@ConsolidateBudget')->name('resort.budget.consolidatebudget');
    Route::get( '/budget/compare-budget/{id}/{budgetid}','BudgetController@CompareBudget')->name('resort.budget.comparebudget');
    // AJAX-only Regenerate AI for Compare Budget — replaces the old
    // `?regenerate=1` full-page-refresh flow with an in-place table swap.
    Route::post('/budget/compare-budget/{id}/{budgetid}/regenerate-ai', 'BudgetController@CompareBudgetRegenerateAi')->name('resort.budget.comparebudget.regenerateAi');
    Route::get( '/budget/config','BudgetController@config')->name('resort.budget.config');

    Route::get('/workforce-planning/position-config', 'PositionConfigController@index')->name('resort.positionconfig.index');
    Route::post('/workforce-planning/position-config', 'PositionConfigController@store')->name('resort.positionconfig.store');

    Route::post( '/budget/upload/config-files','BudgetController@UploadconfigFiles')->name('resort.budget.UploadconfigFiles');
    Route::post( '/budget/resort-all-department-wise','BudgetController@UpdateResortBudgetPositionWise')->name('resort.UpdateResortPositionWise');

    // New route for approving the budget
    Route::post('/budget/approve', 'BudgetController@approveBudget')->name('resort.budget.approve');
    Route::post('/budget/approve-all', 'BudgetController@approveAllDepartmentBudgets')->name('resort.budget.approveAll');
    Route::get('/budget/{budgetId}/approval-pdf', 'BudgetController@downloadBudgetApprovalPdf')->name('resort.budget.downloadApprovalPdf');

    Route::get('/budget/cost/', 'BudgetCostController@index')->name('resort.budget.index');
    Route::get( '/budget/cost/list','BudgetCostController@costlist')->name('resort.budget.costlist');
    Route::post('/budget/cost/store', 'BudgetCostController@store_costs')->name('resort.budget.storecost');
    // Inline update for sections
    Route::put('/budget/cost/inlineupdate/{id?}', 'BudgetCostController@inlinecostUpdate')->name('resort.budget.inlinecostupdate');
    // Delete a sections
    Route::delete('budget/cost/destroy/{id?}', 'BudgetCostController@destroy_costs')->name('resort.budget.destroycost');

    // Cost Configuration for Casuals & Interns — separate screen/table from
    // Permanent's above (see NonpermanentBudgetCostController for why).
    Route::get('/budget/cost/nonpermanent', 'NonpermanentBudgetCostController@index')->name('resort.budget.nonpermanent.index');
    Route::get('/budget/cost/nonpermanent/list', 'NonpermanentBudgetCostController@costlist')->name('resort.budget.nonpermanent.costlist');
    Route::post('/budget/cost/nonpermanent/store', 'NonpermanentBudgetCostController@store_costs')->name('resort.budget.nonpermanent.storecost');
    Route::put('/budget/cost/nonpermanent/inlineupdate/{id?}', 'NonpermanentBudgetCostController@inlinecostUpdate')->name('resort.budget.nonpermanent.inlinecostupdate');
    Route::delete('budget/cost/nonpermanent/destroy/{id?}', 'NonpermanentBudgetCostController@destroy_costs')->name('resort.budget.nonpermanent.destroycost');

    /** Benifit grid  */
    Route::get('/benifit-grid', 'BenifitGridController@index')->name('resort.benifitgrid.index');
    Route::get('/benifit-grid/list', 'BenifitGridController@list')->name('resort.benifitgrid.list');
    Route::get('/benifit-grid/create', 'BenifitGridController@create')->name('resort.benifitgrid.create');
    Route::post('/benifit-grid/store', 'BenifitGridController@store')->name('resort.benifitgrid.store');
    Route::get('/benifit-grid/edit/{id}', 'BenifitGridController@edit')->name('resort.benifitgrid.edit');
    Route::get('/benifit-grid/view/{id}', 'BenifitGridController@view')->name('resort.benifitgrid.view');
    Route::post('/benifit-grid/update/{id}', 'BenifitGridController@update')->name('resort.benifitgrid.update');
    Route::get('/benifit-grid/pdf/{id}', 'BenifitGridController@pdf')->name('resort.benefitgrid.pdf');

    /**Occupancy **/
    Route::post('/store-occupancy', ['App\Http\Controllers\Resorts\OccupancyController','storeOccupancy'])->name('resort.occupancy.store');
    Route::post('/store-import-datas', ['App\Http\Controllers\Resorts\OccupancyController','ImportDatas'])->name('resort.occupancy.ImportDatas');
    Route::post('/store-bulk-occupancy', ['App\Http\Controllers\Resorts\OccupancyController','storeBulkOccupancy'])->name('resort.bulk-occupancy.store');

    /* End of occupancy */
    /* Employee  */
    Route::get('/get-employee/list', ['App\Http\Controllers\Resorts\EmployeeController','index'])->name('resort.employeelist');
    Route::get('/employee/nationality-data', 'EmployeeController@getEmployeeNationalityData')->name('employee.nationality.data');
    Route::get( '/employee/add', 'EmployeeController@AddEmployee')->name('resort.Add.Employee');

    Route::post('/employee/import', ['App\Http\Controllers\Resorts\EmployeeController','ImportEmployee'])->name('resort.Depat_Position_Emp_Import');
    Route::get( '/employee/export', 'EmployeeController@exportRelatedDepartment')->name('resort.export.Employee');
    Route::get('/import/status/{history}', ['App\Http\Controllers\Resorts\EmployeeController','importStatus'])->name('resort.import.status');

    // Casual & Intern bulk onboarding (Phase 6 of the Casual/Intern support plan)
    Route::get('/employee/import-casual-intern', 'EmployeeController@ImportCasualInternEmployee')->name('resort.employee.importCasualIntern');
    Route::get('/employee/import-casual-intern/template', 'EmployeeController@downloadCasualInternTemplate')->name('resort.employee.downloadCasualInternTemplate');
    Route::post('/employee/import-casual-intern/upload', 'EmployeeController@ImportCasualInternEmployeeUpload')->name('resort.employee.uploadCasualIntern');
    Route::get('/master-import', ['App\Http\Controllers\Resorts\MasterImportController','index'])->name('resort.masterimport.index');
    Route::get( '/attandanceHisotry/export/', ['App\Http\Controllers\Resorts\TimeAndAttendance\EmployeeController','attandanceHisotryExport']);
    /* salary */
    Route::get('/salary-increment/get-increment-details', 'SalaryIncrementController@getIncrementDetails')->name('employee.salaryincrement.get');
    Route::post('/salary-increment/save', 'SalaryIncrementController@saveSalaryIncrement')->name('employee.salaryincrement.save');
    Route::post('/salary-increment/bulk-save', 'SalaryIncrementController@saveBulkSalaryIncrement')->name('employee.bulksalaryincrement.save');

    Route::get( '/budget/export','ConsolidateBudgetController@ExportBudget')->name('resort.budget.GetConsolidateFile');
    Route::get('/resorts/{resortId}/budget/consolidated', 'BudgetController@viewConsolidatedBudget')
    ->name('resort.budget.viewconsolidated');
    Route::post('/resorts/{resortId}/budget/save-cost-assignment', 'BudgetController@saveBudgetCostAssignment')
    ->name('resort.budget.saveCostAssignment');
    Route::post('/resorts/{resortId}/budget/get-configuration', 'BudgetController@getConfiguration')
    ->name('resort.budget.getConfiguration');


    /* end of employee */
    /* Resort Internal Page Permission */
    Route::get( '/get/permission-page', ['App\Http\Controllers\Resorts\ResortInternalPermission','Permissionpage'])->name('resort.Page.Permission');
    Route::post( '/update_internal_permissions', ['App\Http\Controllers\Resorts\ResortInternalPermission','UpdateInternalPermissions'])->name('resorts.update_internal_permissions');
    Route::post( '/search/permissions', ['App\Http\Controllers\Resorts\ResortInternalPermission','SearchPermissions'])->name('resorts.searchPermissions');
    // resort internal page permission end

    // others
    Route::post( '/get/resort-division', ['App\Http\Controllers\Resorts\ResortInternalPermission','GetDivisionWiseDepartment'])->name('resort.get.ResortDivision');

    // others
    Route::post( '/get/position', ['App\Http\Controllers\Resorts\ResortInternalPermission','GetDepartmentWisePosition'])->name('resort.get.position');
    Route::post( '/get/internal-permissions', ['App\Http\Controllers\Resorts\ResortInternalPermission','InternalPermissiones'])->name('resort.get.InternalPermissiones');
    Route::post('/get/occupancy-data', ['App\Http\Controllers\Resorts\OccupancyController', 'getOccupancyData'])->name('occupancy.getData');

    // Notifications
    Route::post('test-push-notification', 'ResortAllNotificationController@testPushNotification')->name('resort.testPushNotification');
    Route::post('workforce-planning/requestmanning', 'ResortAllNotificationController@ManningNotification')->name('resort.manning.notification');
    Route::post('workforce-planning/reminder/request-manning', 'ResortAllNotificationController@ReminderRequestManning')->name('resort.reminder.manning.notification');
    Route::post('workforce-planning/send-to-finance', 'ResortAllNotificationController@SendToFinance')->name('resort.SendToFinance.manning.notification');
    Route::post('workforce-planning/revise-budget', 'ResortAllNotificationController@ReviseBudget')->name('resort.ReviseBudget.manning.notification');
    // End of noftications

    // SiteSettings
    Route::get(  '/site/setting', 'SitesettignsController@index')->name('resort.sitesettings');
    Route::post(   '/site/setting', 'SitesettignsController@UpdateSiteSettings')->name('resort.updatesitesettings');
    Route::post('/site/setting/currency-update','SitesettignsController@UpdateCurrency')->name('sitesetting.UpdateCurrency');

    // Email Config (per-resort SMTP)
    Route::get('/settings/email-config', 'EmailConfigController@index')->name('resort.emailconfig.index');
    Route::post('/settings/email-config', 'EmailConfigController@store')->name('resort.emailconfig.store');
    Route::post('/settings/email-config/test', 'EmailConfigController@test')->name('resort.emailconfig.test');

    Route::post('update/resort-menutype', 'SitesettignsController@UpdateResortMenuType')->name('resort.update.menu-type');
    // End
    Route::post('/get/year-base-positions','WorkforcePlanningDashboardController@GetYearBasePositions')->name('hod.getYearBasePositions');
    Route::get('/get-currency-rates/{resortId}', 'SitesettignsController@getCurrencyRates')->name('getCurrencyRates');;

    //2. Talent Acquisition Module

    Route::get( '/talent-acquisition/view-vacancies', 'TalentAcquisition\VacancyController@index')->name('resort.vacancies.index');
    Route::get( '/talent-acquisition/add-vacancies', 'TalentAcquisition\VacancyController@create')->name('resort.vacancies.create');
    Route::post( '/talent-acquisition/store-vacancies', 'TalentAcquisition\VacancyController@store')->name('resort.vacancies.store');
    Route::get('/talent-acquisition/edit-vacancy/{id}', 'TalentAcquisition\VacancyController@edit')->name('resort.vacancies.edit');
    Route::put('/talent-acquisition/update-vacancy/{id}', 'TalentAcquisition\VacancyController@update')->name('resort.vacancies.update');
    Route::get('/talent-acquisition/get-rank', 'TalentAcquisition\VacancyController@getRank')->name('resort.getRank');
    Route::get('/talent-acquisition/replacement-candidates', 'TalentAcquisition\VacancyController@getReplacementCandidates')->name('resort.vacancies.replacementCandidates');
    Route::get('/talent-acquisition/positions-by-vacancy-type', 'TalentAcquisition\VacancyController@getPositionsByVacancyType')->name('resort.vacancies.positionsByType');
    // Route::get('/talent-acquisition/FreshApplicant', 'TalentAcquisition\VacancyController@GetAllApplicatioWiseVacancies')->name('');

    Route::get('/talent-acquisition/vacancies-grid-view', 'TalentAcquisition\VacancyController@GridViewData')->name('ta.vacancies.GirdData');

    Route::get('/talent-acquisition/get-applicant-list', 'TalentAcquisition\VacancyController@GetAllApplicatioWiseVacancies')->name('resort.vacancies.GetapplicantList');

    Route::get( 'talent-acquisition/view-all-vacancies', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','GetViewVacancies'])->name('resort.ta.ViewVacancies');
    Route::get( 'talent-acquisition/casual-intern-vacancies', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','CasualInternVacancies'])->name('resort.ta.CasualInternVacancies');
    Route::get( 'talent-acquisition/all-vacancies', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','GetAllVacancies'])->name('resort.ta.GetAllVacancies');
    Route::post( '/talent-acquisition/get-vacancy-status', 'TalentAcquisition\VacancyController@getVacancyStatus')->name('resort.vacancies.getstatus');
    Route::post( '/talent-acquisition/vacancy/out-of-budget-review', 'TalentAcquisition\VacancyController@processOutOfBudgetReview')->name('resort.vacancies.outOfBudgetReview');
    Route::get( '/talent-acquisition/vacancy/{id}/approval-letter', 'TalentAcquisition\VacancyController@downloadHiringApprovalLetter')->name('resort.vacancies.downloadApprovalLetter');
    Route::get( '/talent-acquisition/vacancy/{id}/recruit-form-options', 'TalentAcquisition\VacancyController@getRecruitFormOptions')->name('resort.vacancies.recruitFormOptions');
    Route::post( '/talent-acquisition/vacancy/{id}/mark-recruited', 'TalentAcquisition\VacancyController@markAsRecruited')->name('resort.vacancies.markRecruited');

    Route::get( 'talent-acquisition/alltodolist', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','ViewAllToDo'])->name('resort.ta.alltodolist');
    Route::get( 'talent-acquisition/shortlisted/applicants', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','shortlistedapplicantsShareLink'])->name('resort.ta.shortlistedapplicants');
    Route::get( 'talent-acquisition/shortlisted/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','shortlisted'])->name('resort.ta.shortlisted');
    Route::get( 'talent-acquisition/upcoming-applicants', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','UpcomingApplicants'])->name('resort.ta.UpcomingApplicants');
    Route::post('/talent-acquisition/vacancy/{id}/close', 'TalentAcquisition\VacancyController@closeVacancy')->name('resort.vacancies.close');
    Route::post('/talent-acquisition/vacancy/{id}/reopen', 'TalentAcquisition\VacancyController@reopenVacancy')->name('resort.vacancies.reopen');
    Route::post( 'talent-acquisition/get/add-interview-link', ['App\Http\Controllers\Resorts\TalentAcquisition\VacancyController','AddInterViewLink'])->name('resort.ta.AddInterViewLink');

    Route::get( '/get/talent-acquisition/configration', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','index'])->name('resort.ta.configration');

    Route::post( '/get/talent-acquisition/final-approval', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','FianlApproval'])->name('resort.ta.FinalApproval');
    Route::post('/talent-acquisition//final-approval/save', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController', 'saveFinalApproval'])
     ->name('ta.finalApproval.save');
    // Questionnaire Controller
    Route::get( '/get/talent-acquisition/questionnaire', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','index'])->name('resort.ta.Questionnaire');

    Route::get( '/get/talent-acquisition/add-questionnaire', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','create'])->name('resort.ta.add.Questionnaire');
    Route::post('/talent-acquisition/store.',['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','store'])->name('resort.ta.store.Questionnaire');
    Route::get('/talent-acquisition/get-resort-wise-question', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','getResortWiseQuestion'])->name('resort.ta.getResortWiseQuestion');
    Route::post('/talent-acquisition/inline-question-update', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','update'])->name('resort.ta.update.Questionnaire');

    Route::post('talent-acquisition/destroy-questions/', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','destroy'])->name('resort.ta.destroyQuestions');
    Route::get( '/talent-acquisition/view-questions/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','show'])->name('resort.ta.Questions.show');
    Route::get( '/talent-acquisition/edit-questions/{id}/edit', ['App\Http\Controllers\Resorts\TalentAcquisition\QuestionnaireController','edit'])->name('resort.ta.Questions.edit');

    Route::post('talent-acquisition/position-sections/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','PositionSections'])->name('resort.ta.PositionSections');
    Route::post('talent-acquisition/add-agent/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','AddTicketAgent'])->name('resort.ta.add.Agent');
    Route::put('/talent-acquisition/inline-agent-update/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','inlineUpdateAgent'])->name('resort.ta.inlineUpdateAgent');

    Route::get( '/get/talent-acquisition/get-resort-agent-ticket-list', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','GetAgentTicketList'])->name('resort.ta.getResortAgentTicketList');
    Route::delete('/talent-acquisition/destroy-agentList/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','DestroyAgentList'])->name('resort.ta.destroyAgentList');

    //Hiring source
    Route::post('talent-acquisition/add-hiring-source/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','AddHiringSource'])->name('resort.ta.add.source');
    Route::get( 'talent-acquisition/get-hiring-source/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','GetHiringSource'])->name('resort.ta.get.source');
    Route::delete('talent-acquisition/delete-hiring-source/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','DestroyHiringSource'])->name('resort.ta.delete.source');

    //Service provider
    Route::post('talent-acquisition/add-service-provider/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','AddServiceProvider'])->name('resort.ta.add.provider');
    Route::get( 'talent-acquisition/get-service-provider/', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','GetServiceProvider'])->name('resort.ta.get.provider');
    Route::delete('talent-acquisition/delete-service-provider/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','DestroyServiceProvider'])->name('resort.ta.delete.provider');

    Route::post('talent-acquisition/terms-and-conditions/store', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','storeOrUpdateTC'])->name('resort.ta.termscondition.storeOrUpdate');

    // Extra Fields Configuration
    Route::post('talent-acquisition/template-extra-fields/store', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','storeOrUpdateExtraFields'])->name('resort.ta.templateExtraFields.storeOrUpdate');

    Route::post('/talent-acquisition/job-description', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','store'])->name('resort.ta.jobdescription.store');

    Route::get( '/talent-acquisition/get/job-description', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','index'])->name('resort.ta.jobdescription.index');
    Route::get( '/talent-acquisition/get/job-description/list', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','GetJobDescList'])->name('resort.ta.jobdescription.GetJobDescList');
    Route::get( '/talent-acquisition/job-description/{id}/edit', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','edit'])->name('resort.ta.jobdescription.edit');

    Route::put( '/talent-acquisition/job-description/update/{id}/', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','update'])->name('resort.ta.jobdescription.update');
    Route::delete( '/talent-acquisition/job-description/destroy/{id}/', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','destroy'])->name('resort.ta.jobdescription.destroy');
    Route::get( '/talent-acquisition/job-description/show/{id}/', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','show'])->name('resort.ta.jobdescription.show');
    Route::get( '/talent-acquisition/job-description/download/{slug}/', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','download'])->name('resort.ta.jobdescription.download');

    // Per-employee JD issuance / e-signature consent tracking
    Route::get('/talent-acquisition/job-description/{id}/advisory', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','getAdvisory'])->name('resort.ta.jobdescription.advisory');
    Route::post('/talent-acquisition/job-description/{id}/resolve-advisory', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','resolveAdvisory'])->name('resort.ta.jobdescription.resolveAdvisory');
    Route::post('/talent-acquisition/job-description/{id}/issue', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','issueToEmployees'])->name('resort.ta.jobdescription.issue');
    Route::get('/talent-acquisition/job-description/{id}/employee-records', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','GetEmployeeRecordsList'])->name('resort.ta.jobdescription.employeeRecords');
    Route::post('/talent-acquisition/job-description-employee-record/{id}/resend', ['App\Http\Controllers\Resorts\TalentAcquisition\JobDescriptionController','resendDeclined'])->name('resort.ta.jobdescription.resend');
    // Job Advertisement
    Route::get('/talent-acquisition/job-advertisement', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','index'])->name('resort.ta.jobadvertisment.index');
    Route::get('/talent-acquisition/job-advertisement/list', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','getList'])->name('resort.ta.jobadvertisment.getList');
    Route::post('/talent-acquisition/job-advertisement/upload', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','StoreJobAvd'])->name('resort.ta.jobadvertisment.upload');
    Route::delete('/talent-acquisition/job-advertisement/destroy/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','destroy'])->name('resort.ta.jobadvertisment.destroy');
    Route::get('/talent-acquisition/job-advertisement/download/{vacancyId?}', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','downloadComposedAd'])->name('resort.ta.jobadvertisment.download');

    Route::Post('/talent-acquisition/hold-vcancies', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','TaHoldVcanciesNotification'])->name('resort.ta.HiringNotification');

    Route::Post('/talent-acquisition/rejection-vcancies', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','TaRejectionVcanciesNotification'])->name('resort.ta.RejectionVcancies');

    Route::Post('/talent-acquisition/approved-vcancies', ['App\Http\Controllers\Resorts\TalentAcquisition\ConfigController','TaApprovedVcanciesNotification'])->name('resort.ta.ApprovedVcancies');

    Route::Post('/talent-acquisition/generate-adv-link', ['App\Http\Controllers\Resorts\TalentAcquisition\JobAdvertisementController','GenrateAdvLink'])->name('resort.ta.GenrateAdvLink');

    // show the Applicants
    Route::get('/talent-acquisition/applicants/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','VacnacyWiseApplicants'])->name('resort.ta.Applicants');
    Route::get('/talent-acquisition/fresh-applicant', 'TalentAcquisition\VacancyController@GetAllApplicatioWiseVacancies')->name('resort.vacancies.FreshApplicant');

    Route::get('/talent-acquisition/vacancies/fresh-applicant', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetVacnacyWiseApplicants'])->name('resort.ta.getApplicant');
    Route::post('/talent-acquisition/applicant/wai-insights', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','WaiApplicantInsights'])->name('resort.ta.WaiInsights');
    Route::Post('/talent-acquisition/applicant-note', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','ApplicantNote'])->name('resort.ta.ApplicantNote');

    Route::post('/talent-acquisition/applicant-status', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','ApplicantWiseStatus'])->name('resort.ta.ApplicantWiseStatus');
    Route::get('/talent-acquisition/user/applicant-side-bar/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','TaUserApplicantsSideBar'])->name('resort.ta.TaUserApplicantsSideBar');
    Route::post('/talent-acquisition/applicant/{id}/generate-ai-analysis', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GenerateApplicantAiAnalysis'])->name('resort.ta.GenerateApplicantAiAnalysis');
    // Moved from the "no login" route group — this is an internal HR page
    // (Talent Pool) that was reachable unauthenticated and crashed with
    // "Attempt to read property 'type' on null" instead of redirecting to
    // login, since the controller assumes Auth::guard('resort-admin')->user()
    // is never null.
    Route::get('/talent-pool', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','TalentPool'])->name('resort.ta.TalentPool');
    Route::post('/get/talent-pool/applicant', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','getTalentPoolGridApplicant'])->name('resort.ta.getTalentPoolApplicant');
    Route::post('/revert-back', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','RevertBack'])->name('resort.ta.RevertBack');
    Route::post('/talent-acquisition/applicant-file-download', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetAwsFiles'])->name('resort.ta.DownloadFile');
    Route::post('/talent-acquisition/applicant-file-download-all', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetAllAwsFiles'])->name('resort.ta.DownloadAllFiles');
    Route::get('/talent-acquisition/applicant-file-download-all-zip/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','DownloadAllFilesZip'])->name('resort.ta.DownloadAllFilesZip');


    Route::post('/talent-acquisition/get-applicant-wise-grid-wise', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','getApplicantWiseGridWise'])->name('resort.ta.getApplicantWiseGridWise');
    Route::get('/talent-acquisition/get-applicant-wise-notes/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','getApplicantWiseNotes'])->name('resort.ta.getApplicantWiseNotes');
    Route::post('/talent-acquisition/interview-request', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','InterviewRequest'])->name('resort.ta.InterviewRequest');
    Route::post('/talent-acquisition/send-interview-email', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','SendInterviewEmail'])->name('resort.ta.SendInterviewEmail');
    Route::post('/talent-acquisition/reschedule-interview', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','RescheduleInterview'])->name('resort.ta.RescheduleInterview');
    Route::post('/talent-acquisition/remove-from-shortlist', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','RemoveFromShortlist'])->name('resort.ta.RemoveFromShortlist');
    Route::post('/talent-acquisition/delete-pending-interview', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','DeletePendingInterview'])->name('resort.ta.DeletePendingInterview');

    Route::post('/talent-acquisition/get-slots', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','ApplicantTimeZoneget'])->name('resort.ta.ApplicantTimeZoneget');
    Route::post('/talent-acquisition/approved-or-sort-applicant-wise-status', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','ApprovedOrSortApplicantWiseStatus'])->name('resort.ta.ApprovedOrSortApplicantWiseStatus');
    Route::post('/talent-acquisition/round-wise-form', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','RoundWiseForm'])->name('resort.ta.RoundWiseForm');
    Route::post('/talent-acquisition/destroy-applicant', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','destoryApplicant'])->name('resort.ta.destoryApplicant');
    Route::post('/talent-acquisition/get-date-click-wise-upcoming-interview', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetDateclickWiseUpcomingInterview'])->name('resort.ta.GetDateclickWiseUpcomingInterview');

    // Offer Letter & Contract
    Route::post('/talent-acquisition/send-offer-letter', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','sendOfferLetter'])->name('resort.ta.sendOfferLetter');
    Route::post('/talent-acquisition/send-contract', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','sendContract'])->name('resort.ta.sendContract');
    Route::get('/talent-acquisition/offer-contract/{id}/download', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','downloadOfferContract'])->whereNumber('id')->name('resort.ta.offerContract.download');

    // Document Templates (Offer Letter & Contract) — CRUD pages
    Route::get('/talent-acquisition/offer-letter-templates', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','index'])->name('resort.ta.offerLetterTemplates.index')->defaults('type', 'offer_letter');
    Route::get('/talent-acquisition/offer-letter-templates/list', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','getList'])->name('resort.ta.offerLetterTemplates.list')->defaults('type', 'offer_letter');
    Route::get('/talent-acquisition/contract-templates', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','index'])->name('resort.ta.contractTemplates.index')->defaults('type', 'contract');
    Route::get('/talent-acquisition/contract-templates/list', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','getList'])->name('resort.ta.contractTemplates.list')->defaults('type', 'contract');
    Route::post('/talent-acquisition/document-template/store', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','store'])->name('resort.ta.documentTemplate.store');
    Route::put('/talent-acquisition/document-template/set-default/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','setDefault'])->name('resort.ta.documentTemplate.setDefault');
    Route::delete('/talent-acquisition/document-template/destroy/{id?}', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','destroy'])->name('resort.ta.documentTemplate.destroy');
    Route::get('/talent-acquisition/document-template/{id}/download', ['App\Http\Controllers\Resorts\TalentAcquisition\TaDocumentTemplateController','download'])->whereNumber('id')->name('resort.ta.documentTemplate.download');

    // Rejected Applications & Review Reminders
    Route::get('/talent-acquisition/rejected-applicants', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','RejectedApplicants'])->name('resort.ta.RejectedApplicants');
    Route::get('/talent-acquisition/rejected-applicants-list', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetRejectedApplicants'])->name('resort.ta.GetRejectedApplicants');
    Route::get('/talent-acquisition/review-reminders', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','ReviewReminders'])->name('resort.ta.ReviewReminders');
    Route::get('/talent-acquisition/review-reminders-list', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','GetReviewReminders'])->name('resort.ta.GetReviewReminders');

    // Talent Pool enhancements
    Route::post('/talent-acquisition/send-consent-request', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','sendConsentRequest'])->name('resort.ta.sendConsentRequest');
    Route::post('/talent-acquisition/check-availability', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','checkAvailability'])->name('resort.ta.checkAvailability');
    Route::post('/talent-acquisition/delete-talent-pool-applicant', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','deleteTalentPoolApplicant'])->name('resort.ta.deleteTalentPoolApplicant');

    Route::post('/talent-acquisition/save-salary-allocation', ['App\Http\Controllers\Resorts\TalentAcquisition\ApplicantsController','saveSalaryAllocation'])->name('resort.ta.saveSalaryAllocation');

    // Email Tamplate start

    Route::get('/talent-acquisition/email-templates', ['App\Http\Controllers\Resorts\TalentAcquisition\TaEmailTemplateController','index'])->name('resort.ta.emailtemplates');
    Route::get('/talent-acquisition/get-email-template/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\TaEmailTemplateController','Show'])->name('resort.ta.EmailTemplate');
    Route::put('/talent-acquisition/store-email-template/{id}', ['App\Http\Controllers\Resorts\TalentAcquisition\TaEmailTemplateController','Store'])->name('resort.ta.StoreEmailTemplate');

    //Interview Assessment Form builder
    Route::get('/interview-assessment/create', 'TalentAcquisition\InterviewAssessmentController@create')->name('interview-assessment.create');
    Route::post('/interview-assessment/store', 'TalentAcquisition\InterviewAssessmentController@store')->name('interview-assessment.store');
    Route::get('/interview-assessment', 'TalentAcquisition\InterviewAssessmentController@index')->name('interview-assessment.index');
    Route::get('/interview-assessment/list', 'TalentAcquisition\InterviewAssessmentController@list')->name('interview-assessment.list');
    Route::get('/interview-assessment/edit/{id}', 'TalentAcquisition\InterviewAssessmentController@edit')->name('interview-assessment.edit');
    Route::post('/interview-assessment/update/{id}', 'TalentAcquisition\InterviewAssessmentController@update')->name('interview-assessment.update');
    Route::delete('/interview-assessment/delete/{id}', 'TalentAcquisition\InterviewAssessmentController@delete')->name('interview-assessment.delete');

    Route::get('/interview-assessment/responses/{formId}', 'TalentAcquisition\InterviewAssessmentController@listResponses')->name('interview-assessment.responses');
    Route::get('/interview-assessment/{position_id}/{applicant_id}','TalentAcquisition\InterviewAssessmentController@show')->name('interview-assessment.show');
    Route::post('/interview-assessment/{id}/response', 'TalentAcquisition\InterviewAssessmentController@saveResponse')->name('interview-assessment.saveResponse');
    Route::get('/interview-assessment/view/{formId}/{responseId}', 'TalentAcquisition\InterviewAssessmentController@viewResponse')->name('interview-assessment.viewResponse');
    Route::get('/interview-assessment/download/{formId}/{responseId}', 'TalentAcquisition\InterviewAssessmentController@downloadResponsePdf')->name('interview-assessment.downloadResponsePdf');

    //offline interview
    Route::get('/get-departments-by-divisions/{divid}','TalentAcquisition\OfflineInterviewController@getDepartmentsByDivision')->name('departments.get');
    Route::get('/get-sections-by-department/{deptid}','TalentAcquisition\OfflineInterviewController@getSectionsByDept')->name('sections.get');
    Route::get('/get-positions-by-department/{deptid}','TalentAcquisition\OfflineInterviewController@getPositionByDept')->name('positions.get');
    Route::get('/get-reporting-employess-by-department/{deptid}','TalentAcquisition\OfflineInterviewController@getReportingEmployess')->name('reporting.employees.get');

    Route::get('/offline-interview', 'TalentAcquisition\OfflineInterviewController@index')->name('offline-interview.index');

    Route::post( '/top-hiring-sources', 'TalentAcquisitionDashboardController@topHiringSources')->name('resort.ta.topHiringSources');
    Route::get( '/talent-acquisition/get-offline-interview', ['App\Http\Controllers\Resorts\TalentAcquisition\OfflineInterviewController','create'])->name('offline-interview.create');

    // Offline Interview wizard — step endpoints + finalize + delete.
    Route::get('/offline-interview/vacancy/{id}', 'TalentAcquisition\OfflineInterviewController@getVacancyDetails')->name('offline-interview.vacancyDetails')->where('id', '[0-9]+');
    Route::post('/offline-interview/save-step-1', 'TalentAcquisition\OfflineInterviewController@saveStep1')->name('offline-interview.saveStep1');
    Route::post('/offline-interview/save-step-2', 'TalentAcquisition\OfflineInterviewController@saveStep2')->name('offline-interview.saveStep2');
    Route::post('/offline-interview/save-step-3', 'TalentAcquisition\OfflineInterviewController@saveStep3')->name('offline-interview.saveStep3');
    Route::post('/offline-interview/save-step-4', 'TalentAcquisition\OfflineInterviewController@saveStep4')->name('offline-interview.saveStep4');
    Route::post('/offline-interview/finalize',    'TalentAcquisition\OfflineInterviewController@finalize')->name('offline-interview.finalize');
    Route::delete('/offline-interview/{id}',      'TalentAcquisition\OfflineInterviewController@destroy')->name('offline-interview.destroy')->where('id', '[0-9]+');
    Route::get('/offline-interview/document/{id}', 'TalentAcquisition\OfflineInterviewController@downloadDocument')->name('offline-interview.document')->where('id', '[0-9]+');

    //End of Talent Acquisition

    // Time and Attendance Dashboard
    Route::get('/time-and-attendance/configration', 'TimeAndAttendance\ConfigrationController@index')->name('resort.timeandattendance.Configration');
    Route::post( '/time-and-attendance/shift-store', 'TimeAndAttendance\ConfigrationController@ShiftStore')->name('resort.timeandattendance.ShiftStore');
    Route::post( '/time-and-attendance/remove-shift', 'TimeAndAttendance\ConfigrationController@removeshift')->name('resort.timeandattendance.removeShift');
    Route::post( '/time-and-attendance/geo-fencing', 'TimeAndAttendance\ConfigrationController@GeoLocation')->name('resort.timeandattendance.GeoFencing');

    // Geofence Zones CRUD
    Route::get('/time-and-attendance/geofences', 'TimeAndAttendance\ConfigrationController@geofenceList')->name('resort.geofences.list');
    Route::post('/time-and-attendance/geofences/store', 'TimeAndAttendance\ConfigrationController@geofenceStore')->name('resort.geofences.store');
    Route::post('/time-and-attendance/geofences/update/{id}', 'TimeAndAttendance\ConfigrationController@geofenceUpdate')->name('resort.geofences.update');
    Route::post('/time-and-attendance/geofences/delete/{id}', 'TimeAndAttendance\ConfigrationController@geofenceDelete')->name('resort.geofences.delete');
    Route::post('/time-and-attendance/geofences/toggle/{id}', 'TimeAndAttendance\ConfigrationController@geofenceToggle')->name('resort.geofences.toggle');
    Route::get('/time-and-attendance/geofence-zones', 'TimeAndAttendance\ConfigrationController@geofencePage')->name('resort.geofences.page');
    Route::post( '/time-and-attendance/resort-holiday', 'TimeAndAttendance\ConfigrationController@ResortHoliday')->name('resort.timeandattendance.ResortHoliday');
    Route::get('/time-and-attendance/public-holiday-list', 'TimeAndAttendance\ConfigrationController@Publicholidaylist')->name('resort.timeandattendance.publicholidaylist');
    Route::post( '/time-and-attendance/resort-holiday-update', 'TimeAndAttendance\ConfigrationController@ResortHolidayUpdate')->name('resort.timeandattendance.ResortHolidayUpdate');
    Route::post( '/time-and-attendance/resort-holiday-delete', 'TimeAndAttendance\ConfigrationController@ResortHolidaydelete')->name('resort.timeandattendance.ResortHolidaydelete');
    Route::post( '/time-and-attendance/holiday-file-upload', 'TimeAndAttendance\ConfigrationController@HolidayfileUpload')->name('resort.timeandattendance.HolidayfileUpload');
    Route::post('/time-and-attendance/color-themes/save', 'TimeAndAttendance\ConfigrationController@saveColorThemes')->name('colorThemes.save');
    Route::post('/time-and-attendance/color-themes/delete', 'TimeAndAttendance\ConfigrationController@delete')->name('colorThemes.delete');
    Route::post('/time-and-attendance/export', 'TimeAndAttendance\ConfigrationController@exportAttendance')->name('attendance.export');
    Route::get('/time-and-attendance/create-duty-roster', 'TimeAndAttendance\DutyRosterController@CreateDutyRoster')->name('resort.timeandattendance.CreateDutyRoster');
    Route::post('/time-and-attendance/duty-roster-and-leave', 'TimeAndAttendance\DutyRosterController@DutyRosterandLeave')->name('resort.timeandattendance.DutyRosterandLeave');
    Route::post('/time-and-attendance/store-duty-roster', 'TimeAndAttendance\DutyRosterController@StoreDutyRoster')->name('resort.timeandattendance.StoreDutyRoster');
    Route::post('/time-and-attendance/update-duty-roster', 'TimeAndAttendance\DutyRosterController@UpdateDutyRoster')->name('resort.timeandattendance.UpdateDutyRoster');
    Route::post('/time-and-attendance/update-duty-roster-geofence', 'TimeAndAttendance\DutyRosterController@UpdateDutyRosterGeofence')->name('resort.timeandattendance.UpdateDutyRosterGeofence');
    Route::get('/time-and-attendance/view-duty-roster', 'TimeAndAttendance\DutyRosterController@ViewDutyRoster')->name('resort.timeandattendance.ViewDutyRoster');
    Route::get('/time-and-attendance/roster-occupied-dates', 'TimeAndAttendance\DutyRosterController@RosterOccupiedDates')->name('resort.timeandattendance.RosterOccupiedDates');

    Route::get('/time-and-attendance/dutyroster/dashboard-list', 'TimeandAttendanceDashboardController@HodDutyRosterdashboardTable')->name('resort.timeandattendance.DutyRosterdashboardTable');
    Route::get('/time-and-attendance/month/over-time-chart/{date}', 'TimeandAttendanceDashboardController@MonthOverTimeChart')->name('resort.timeandattendance.MonthOverTimeChart');
    Route::get('/time-and-attendance/get/year-wise-attandance-data/{year}/{date}', 'TimeandAttendanceDashboardController@GetYearWiseAttandanceData')->name('resort.timeandattendance.GetYearWiseAttandanceData');
    Route::post('/time-and-attendance/dutyroster/search', 'TimeAndAttendance\DutyRosterController@DutyRosterSearch')->name('resort.timeandattendance.DutyRosterSearch');
    Route::get('/time-and-attendance/location-history', 'TimeAndAttendance\DutyRosterController@LocationHistory')->name('resort.timeandattendance.LocationHistory');
    Route::get('/time-and-attendance/overtime', 'TimeAndAttendance\DutyRosterController@OverTime')->name('resort.timeandattendance.OverTime');
    Route::get('/time-and-attendance/overtime-filter', 'TimeAndAttendance\DutyRosterController@OverTimeFilter')->name('resort.timeandattendance.OverTimeFilter');
    Route::post('/time-and-attendance/store-overtime', 'TimeAndAttendance\DutyRosterController@StoreOverTime')->name('resort.timeandattendance.StoreOverTime');
    Route::get('/time-and-attendance/employee', 'TimeAndAttendance\EmployeeController@index')->name('resort.timeandattendance.employee');
    Route::get('/time-and-attendance/search-employeegird', 'TimeAndAttendance\EmployeeController@SearchEmployeegird')->name('resort.timeandattendance.SearchEmployeegird');
    Route::get('/time-and-attendance/employee-list', 'TimeAndAttendance\EmployeeController@EmployeeList')->name('resort.timeandattendance.EmployeeList');
    Route::get('/time-and-attendance/employee-details/{id}', 'TimeAndAttendance\EmployeeController@EmployeeDetails')->name('resort.timeandattendance.employee.details');
    Route::post('/time-and-attendance/update-attendance-history', 'TimeAndAttendance\EmployeeController@HistoryUpdate')->name('resort.timeandattendance.updateattandancehistory');
    Route::get('/time-and-attendance/attendance-history/{id}', 'TimeAndAttendance\EmployeeController@AttandanceHisotry')->name('resort.timeandattendance.employee.AttandanceHisotry');


    Route::get('/time-and-attendance/register', 'TimeAndAttendance\AttandanceRegisterController@Index')->name('resort.timeandattendance.AttandanceRegister');
    Route::get('/time-and-attendance/todolist', 'TimeandAttendanceDashboardController@Todolist')->name('resort.timeandattendance.todolist');
    Route::get('/time-and-attendance/get-overtime-entries', 'TimeandAttendanceDashboardController@GetOvertimeEntries')->name('resort.timeandattendance.GetOvertimeEntries');
    Route::post('/time-and-attendance/update-overtime-status', 'TimeandAttendanceDashboardController@UpdateOvertimeStatus')->name('resort.timeandattendance.UpdateOvertimeStatus');
    Route::post('/time-and-attendance/overtime/status-update', 'TimeAndAttendance\EmployeeController@OTStatusUpdate')->name('resort.timeandattendance.OTStatusUpdate');
    Route::post('/time-and-attendance/manual-check-in-out', 'TimeandAttendanceDashboardController@ManualCheckInOut')->name('resort.timeandattendance.ManualCheckInOut');
    Route::match(['get', 'post'], '/time-and-attendance/employee-details-print', 'TimeAndAttendance\EmployeeController@EmpDetailsPrint')->name('resort.timeandattendance.EmpDetailsPrint');
    Route::match(['get', 'post'], '/time-and-attendance/attendance-history-export', 'TimeAndAttendance\EmployeeController@attandanceHisotryExport')->name('resort.export.attandanceHisotry');

    Route::post('/time-and-attendance/employee-details-filter', 'TimeAndAttendance\EmployeeController@EmpDetailsFilters')->name('resort.timeandattendance.EmpDetailsFilters');

    // Hr Dashboard
    Route::get('/time-and-attendance/hr-duty-roster/dashboard-list', 'TimeandAttendanceDashboardController@HrDutyRosterdashboardTable')->name('resort.timeandattendance.HrDutyRosterdashboardTable');
    Route::get('/time-and-attendance/hr-month-over-time-chart/{Dept_id}/{date}', 'TimeandAttendanceDashboardController@HRMonthOverTimeChart')->name('resort.timeandattendance.HRMonthOverTimeChart');
    Route::get('/time-and-attendance/get-year-hr-wise-attendance-data/{Year}/{Dept_id}/{date}', 'TimeandAttendanceDashboardController@GetYearHrWiseAttandanceData')->name('resort.timeandattendance.GetYearHrWiseAttandanceData');
    Route::get('/time-and-attendance/hr-dashboard-count/{date}', 'TimeandAttendanceDashboardController@HrDashboardCount')->name('resort.timeandattendance.HrDashboardCount');
    Route::get('/time-and-attendance/hod-dashboard-count/{date}', 'TimeandAttendanceDashboardController@HodDashboardCount')->name('resort.timeandattendance.HodDashboardCount');

    Route::post('/time-and-attendance/checkout/time-missing', 'TimeAndAttendance\AttandanceRegisterController@CheckoutTimeMissing')->name('resort.timeandattendance.CheckoutTimeMissing');
    Route::get('/time-and-attendance/register-roster-search', 'TimeAndAttendance\AttandanceRegisterController@ResigterRosterSearch')->name('resort.timeandattendance.ResigterRosterSearch');
    Route::get('/time-and-attendance/download-attendance-template', 'TimeAndAttendance\AttandanceRegisterController@downloadTemplate')->name('resort.timeandattendance.DownloadAttendanceTemplate');
    Route::post('/time-and-attendance/import-attendance', 'TimeAndAttendance\AttandanceRegisterController@ImportAttandance')->name('resort.timeandattendance.ImportAttandance');

    // Casual & Intern attendance — no mobile app access, so a supervisor
    // marks their daily status and allocates their duty roster from here.
    Route::get('/time-and-attendance/nonpermanent', 'TimeAndAttendance\AttandanceRegisterController@nonPermanentIndex')->name('resort.timeandattendance.nonpermanent.index');
    Route::get('/time-and-attendance/nonpermanent/list', 'TimeAndAttendance\AttandanceRegisterController@nonPermanentList')->name('resort.timeandattendance.nonpermanent.list');
    Route::get('/time-and-attendance/nonpermanent/month', 'TimeAndAttendance\AttandanceRegisterController@nonPermanentMonth')->name('resort.timeandattendance.nonpermanent.month');
    Route::post('/time-and-attendance/nonpermanent/mark', 'TimeAndAttendance\AttandanceRegisterController@nonPermanentMark')->name('resort.timeandattendance.nonpermanent.mark');
    Route::post('/time-and-attendance/nonpermanent/allocate-roster', 'TimeAndAttendance\AttandanceRegisterController@nonPermanentAllocateRoster')->name('resort.timeandattendance.nonpermanent.allocateRoster');

    //end of time Attendance Module

   //Leave Module Start

    Route::get('/leave/configuration', 'Leave\ConfigController@index')->name('leave.configration');
    Route::post('/leaves/category/store', 'Leave\ConfigController@store_leaves_category')->name('leaves.category.store');
    Route::post('/leaves/categories/update/{id}', 'Leave\ConfigController@update_leaves_category')->name('leaves.category.update');
    Route::delete('/leaves/categories/delete/{id}', 'Leave\ConfigController@delete_leaves_category')->name('leaves.category.delete');
    Route::post('/leaves/get-eligible', 'Leave\ConfigController@getEligibleLeaves')->name('leaves.getEligible');

    Route::get('/upcoming-holidays', 'Leave\DashboardController@get_upcomimg_holidays')->name('resort.upcomingholiday.list');
    Route::get('/upcoming-birthdays/list', 'Leave\DashboardController@getUpcomingBirthdaysList')->name('resort.upcomingBirthdays.list');
    Route::post('/send-birthday-notification', 'Leave\DashboardController@sendBirthdayNotification')->name('birthday.notification.send');

    Route::post('/transportation-options/submit', 'Leave\ConfigController@submitTransportationOptions')->name('submit.transportation');

    Route::get('/leave/apply','Leave\LeaveController@index')->name('leave.apply');
    Route::get('/leave/apply-data','Leave\LeaveController@applyLeaveData')->name('leave.apply-data');
    // Airport search (Select2 remote-data) — used by Apply Leave's
    // DESTINATION dropdown and the Employee Detail "Leave Destination" field.
    Route::get('/airports/search', 'AirportController@search')->name('resort.airports.search');
    Route::get('/leave/request','Leave\LeaveController@request')->name('leave.request');
    Route::get('/leave/filter/grid', 'Leave\LeaveController@filterLeaveGridRequests')->name('leave.filter.grid');

    Route::get('/leave/details/{leave_id}', 'Leave\LeaveController@details')->name('leave.details');
    Route::get('/leave/leave-histroy', 'Leave\LeaveController@getLeaveHistory')->name('leave.history');
    Route::get('/leave/history/detail', 'Leave\LeaveController@getLeaveHistoryDetail')->name('leave.history.detail');
    Route::get('/leave-history/download-pdf/{empID}', 'Leave\LeaveController@downloadPdf')->name('leave.history.download-pdf');
    // Per-employee Leave page entry used by the Employee Detail "Leave" tab.
    // Resolves the employee's latest leave and redirects to leave.details so
    // the existing rich history view is reused (instead of downloading PDF).
    Route::get('/leave-history/employee/{empID}', 'Leave\LeaveController@employeeLeavePage')->name('leave.employee.page');
    Route::post('/leave/application/store','Leave\LeaveController@store')->name('leave-applications.store');
    Route::post('/leave/travel-check','Leave\LeaveController@travelCheck')->name('leave.travel-check'); // CR 2: pre-submit document check

    Route::get('/get/employees-on-leave', 'Leave\LeaveController@getEmployeesOnLeave')->name('getEmployeesOnLeave');
    Route::get('/get/upcoming-leaves', 'Leave\LeaveController@getUpcomingLeaves')->name('getUpcomingLeaves');
    Route::get('/get/leave-requests', 'Leave\DashboardController@getLeaveRequests')->name('leave-requests.get');

    Route::post('/get/leave-chart', 'Leave\DashboardController@getLeaveChartData')->name('leave-chart-data');
    Route::get('/get/combine-info', 'Leave\LeaveController@getCombineInfo')->name('leaves.combineInfo.get');

    Route::post('/leaves/handle-leave-action', 'Leave\LeaveController@handleLeaveAction')->name('leave.handleAction');
    // Wave C applied AI: e-ticket reading (suggest, HR confirms), risk card, seasonal patterns
    Route::post('/leaves/ai/read-ticket', 'AppliedAiController@readTicket')->name('leave.ai.readTicket')->middleware('throttle:10,1');
    Route::post('/leaves/ai/apply-ticket', 'AppliedAiController@applyTicket')->name('leave.ai.applyTicket');
    Route::get('/leaves/ai/seasonal', 'AppliedAiController@seasonal')->name('leave.ai.seasonal');
    Route::get('/leaves/annual-tickets', 'Leave\AnnualTicketController@index')->name('leave.annualTickets');
    Route::post('/leaves/annual-tickets', 'Leave\AnnualTicketController@store')->name('leave.annualTickets.store');
    Route::post('/leaves/recommend-alternative-dates','Leave\LeaveController@recommendAlternativeDate')->name('leave.recommendAlternativeDate');
    Route::post('/leaves/send-email-to-travel-partner', 'Leave\LeaveController@sendEmailToTravelPartner')
     ->name('send.email.to.travel.partner');

    Route::get('/leave/calendar','Leave\LeaveCalenadarController@index')->name('leave.calendar');
    Route::get('/leaves/calendar-leaves', 'Leave\LeaveCalenadarController@getLeaves')->name('calendar.leaves.get');

    Route::get('/leaves/boarding-pass-requests', 'Leave\BoardingPassController@index')->name('resort.boardingpass.list');
    Route::get('/leaves/boarding-pass-detail', 'Leave\BoardingPassController@getBoardingPassDetail')->name('resort.boardingpass.detail');
    Route::get('/leaves/boarding-pass-application', 'Leave\BoardingPassController@apply')->name('resort.boardingpass.apply');
    Route::post('/leaves/boarding-pass-submit', 'Leave\BoardingPassController@store')->name('resort.boardingpass.store');
    Route::post('/leaves/handle-pass-action', 'Leave\BoardingPassController@BoardingPassStatusUpdate')->name('pass.handleAction');
    Route::get('/leaves/boarding-pass', 'Leave\BoardingPassController@index')->name('resort.boarding-pass');
    Route::post('/leaves/boarding/status-update', 'Leave\BoardingPassController@BoardingPassStatusUpdate')->name('resort.BoardingStatusUpdate');


    Route::get('/leave/template/download', 'Leave\ConfigController@downloadLeaveTemplate')->name('leave.template.download');
    Route::post('/leave/export', 'Leave\ConfigController@exportLeave')->name('leave.export');
    Route::post('/leave/import', 'Leave\ConfigController@ImportLeave')->name('leave.import');

    //  Accommodation

    // Dashboard
    Route::get('accommodation/hr-get/maintanance-request', 'Accommodation\AccommodationDashboardController@HR_Dashobard')->name('resort.accommodation.HrGetMaintananceRequest');
    Route::get('accommodation/aminities', 'Accommodation\AccommodationDashboardController@Aminities')->name('resort.accommodation.Aminities');
    Route::get('accommodation/hod-get/maintanance-request', 'Accommodation\AccommodationDashboardController@Hod_dashboard')->name('resort.accommodation.HODGetMaintananceRequest');

    Route::get('accommodation/hr-complition-request', 'Accommodation\AccommodationDashboardController@AccomComplitionRequest')->name('resort.accommodation.HraccomComplitionRequest');

    Route::get('accommodation/hod-tableassign-task', 'Accommodation\AccommodationDashboardController@HODtableassignTask')->name('resort.accommodation.HODtableassignTask');

    Route::get('accommodation/configuration', 'Accommodation\ConfigrationController@index')->name('resort.accommodation.config.index');
    Route::post('accommodation/inventory/category', 'Accommodation\ConfigrationController@InvenptoryCategoryStore')->name('resort.accommodation.StoreInvCategory');
    Route::get('accommodation/inventory/category/index', 'Accommodation\ConfigrationController@InvenotryCatIndex')->name('resort.accommodation.config.InvenotryCatIndex');
    Route::put('/accommodation/inventory/category/inline-update/{id?}', 'Accommodation\ConfigrationController@CategoryUpdate')->name('resort.accommodation.inlineCatUpdate');
    Route::delete('/accommodation/inventory/category/inline-destroy/{id}', 'Accommodation\ConfigrationController@Catdestory')->name('resort.accommodation.Catdestory');



    Route::post('accommodation/type-store', 'Accommodation\ConfigrationController@AccommodationTypeStore')->name('resort.accommodation.AccommodationTypeStore');
    Route::get('accommodation/index', 'Accommodation\ConfigrationController@AccommodationIndex')->name('resort.accommodation.config.AccommodationIndex');
    Route::put('/accommodation/update/{id?}', 'Accommodation\ConfigrationController@AccommodationUpdate')->name('resort.accommodation.AccommodationUpdate');
    Route::delete('/accommodation/destroy/{id}', 'Accommodation\ConfigrationController@Accommodationdestory')->name('resort.accommodation.Accommodationdestory');

    Route::post('accommodation/building/store', 'Accommodation\ConfigrationController@StoreBuilding')->name('resort.accommodation.StoreBuilding');
    Route::get('accommodation/building/index', 'Accommodation\ConfigrationController@BuildingIndex')->name('resort.accommodation.config.BuildingIndex');
    Route::put('/accommodation/building/update/{id?}', 'Accommodation\ConfigrationController@BuildingUpdate')->name('resort.accommodation.BuildingUpdate');
    Route::delete('/accommodation/building/destroy/{id}', 'Accommodation\ConfigrationController@BuildingDestory')->name('resort.accommodation.BuildingDestory');

    Route::post('accommodation/floor-and-room/store', 'Accommodation\ConfigrationController@StoreFloorandroom')->name('resort.accommodation.StoreFloorandroom');
    Route::get('accommodation/floor-and-room/index', 'Accommodation\ConfigrationController@FloorRoomIndex')->name('resort.accommodation.config.FloorRoomIndex');
    Route::put('/accommodation/floor-and-room/update/{id?}', 'Accommodation\ConfigrationController@FloorAndRoomUpdate')->name('resort.accommodation.FloorAndRoomUpdate');
    Route::delete('/accommodation/floor-and-room/destroy/{id}', 'Accommodation\ConfigrationController@FloorAndRoomDestroy')->name('resort.accommodation.FloorAndRoomDestroy');
    Route::get('accommodation/get-floor', 'Accommodation\ConfigrationController@GetBuildingWiseFloor')->name('resort.accommodation.config.getFloor');
    Route::get('accommodation/get-floor-wise-rooms', 'Accommodation\ConfigrationController@GetFloorWiseRooms')->name('resort.accommodation.config.GetFloorWiseRooms');
    Route::post('accommodation/escalation-day', 'Accommodation\ConfigrationController@EscalationDay')->name('resort.accommodation.config.EscalationDay');
    Route::post('accommodation/default-occupancy-alert', 'Accommodation\ConfigrationController@DefaultOccupancyAlert')->name('resort.accommodation.config.DefaultOccupancyAlert');
    Route::get('accommodation/accommodation-template', 'Accommodation\ConfigrationController@AccommodationTemplete')->name('resort.accommodation.config.AccommodationTemplete');
    Route::get('accommodation/quick-assignment-template', 'Accommodation\ConfigrationController@QuickAssignmentTemplete')->name('resort.accommodation.config.QuickAssignmentTemplete');

    Route::post('accommodation/available-file-store', 'Accommodation\ConfigrationController@AccommodationAvailableFileStore')->name('resort.accommodation.AccommodationAvailableFileStore');
    Route::post('accommodation/quick-assignment-file-store', 'Accommodation\ConfigrationController@QuickAssignmentFileStore')->name('resort.accommodation.QuickAssignmentFileStore');

    // Accommodataion Master
    Route::get('accommodation/master', 'Accommodation\AccommodationMasterController@index')->name('resort.accommodation.AccommodationMaster');
    Route::get('accommodation/get-building-wise-collapsed-data', 'Accommodation\AccommodationMasterController@GetBuildingWiseCollpasedData')->name('resort.accommodation.GetBuildingWiseCollpasedData');
    Route::get('accommodation/employee-accommodation', 'Accommodation\AccommodationMasterController@EmployeeAccommodation')->name('resort.accommodation.EmployeeAccommodation');
    Route::get('accommodation/search-emp-accommodation-grid', 'Accommodation\AccommodationMasterController@SearchEmpAccommodationgird')->name('resort.accommodation.SearchEmpAccommodationgird');
    Route::get('accommodation/emp-accommodation-list', 'Accommodation\AccommodationMasterController@EmpAccommodationList')->name('resort.accommodation.EmpAccommodationList');
    Route::get('accommodation/accommodation-employee-details/{id}', 'Accommodation\AccommodationMasterController@AccommodationEmployeeDetails')->name('resort.accommodation.AccommodationEmployeeDetails');
    Route::post('accommodation/assign-to-employee', 'Accommodation\AccommodationMasterController@AssignMoreAccommodationToEmp')->name('resort.accommodation.AssignMoreAccommodationToEmp');

    Route::get('accommodation/available-accommodation', 'Accommodation\AccommodationMasterController@GetBuilidingWiseAvailableAccommodation')->name('resort.accommodation.AvailableAccommodation');
    Route::get('accommodation/get-building-wise-available-acc-data', 'Accommodation\AccommodationMasterController@GetBuildingWiseAvailableCollpasedData')->name('resort.accommodation.GetBuildingWiseAvailableAccData');


    // Accommodation Manitanance
    Route::get('accommodation/maintenance-request/create', 'Accommodation\MaintananceContorller@CreateMaintenance')->name('resort.accommodation.CreateMaintenanceRequest');
    Route::post('accommodation/maintenance-request/store', 'Accommodation\MaintananceContorller@CreateMaintenanceRequest')->name('resort.accommodation.StoreMaintenanceRequest');
    Route::get('accommodation/get-employee-accommodation', 'Accommodation\MaintananceContorller@getEmployeeAccommodation')->name('resort.accommodation.getEmployeeAccommodation');


    Route::get('accommodation/inventory', 'Accommodation\InventoryController@index')->name('resort.accommodation.inventory');
    Route::post('accommodation/inventory/store', 'Accommodation\InventoryController@StoreInventory')->name('resort.accommodation.StoreInventory');
    Route::get('accommodation/inventory/management', 'Accommodation\InventoryController@InventoryManagement')->name('resort.accommodation.InventoryManagement');

    Route::get('accommodation/historical-inventory', 'Accommodation\InventoryController@HistoricalInventory')->name('resort.accommodation.HisotricalInvenotry');
    Route::put('/accommodation/inventory-update/{id?}', 'Accommodation\InventoryController@Inventoryupdated')->name('resort.accommodation.Inventoryupdated');

    Route::post('accommodation/available-accommodation-store', 'Accommodation\ConfigrationController@AvailableAccommodationStore')->name('resort.accommodation.AvailableAccommodationStore');
    Route::get('accommodation/available-accommodation-list', 'Accommodation\ConfigrationController@AvailableAccommodationIndex')->name('resort.accommodation.AvailableAccommodationIndex');
    Route::delete('accommodation/available-accommodation-destroy/{id?}', 'Accommodation\ConfigrationController@AvailableAccommodationDestroy')->name('resort.accommodation.AvailableAccommodationDestroy');
    Route::post('accommodation/buildings/with-floors', 'Accommodation\\ConfigrationController@StoreBuildingWithFloors')->name('resort.accommodation.StoreBuildingWithFloors');
    Route::post('accommodation/buildings/{id}/floors', 'Accommodation\\ConfigrationController@AddFloorsToBuilding')->name('resort.accommodation.AddFloorsToBuilding');
    Route::get('accommodation/buildings/{id}/floor-genders', 'Accommodation\\ConfigrationController@FloorGenders')->name('resort.accommodation.FloorGenders');
    Route::put('accommodation/buildings/{id}/floors/{floor}/gender', 'Accommodation\\ConfigrationController@FloorGenderUpdate')->name('resort.accommodation.FloorGenderUpdate');
    Route::post('accommodation/trash/{id}/restore', 'Accommodation\\ConfigrationController@RestoreDeleted')->name('resort.accommodation.RestoreDeleted');
    Route::post('accommodation/rooms/setup-batch', 'Accommodation\\ConfigrationController@SetupRoomsBatch')->name('resort.accommodation.SetupRoomsBatch');
    Route::get('accommodation/available-accommodation/{id}/items', 'Accommodation\\ConfigrationController@AvailableAccommodationItems')->name('resort.accommodation.AvailableAccommodationItems');
    Route::put('accommodation/available-accommodation-update/{id?}', 'Accommodation\ConfigrationController@AvailableAccommodationUpdate')->name('resort.accommodation.AvailableAccommodationUpdate');
    Route::get('accommodation/get-beds/{id?}', 'Accommodation\ConfigrationController@getBeds')->name('resort.accommodation.getBeds');
    // Route::get('accommodation/recalculate-inventory', 'Accommodation\ConfigrationController@recalculateInventory')->name('resort.accommodation.recalculateInventory');
    Route::get('accommodation/assign-accommodation', 'Accommodation\AssignAccommodationController@AssignAccommation')->name('resort.accommodation.AssignAccommation');
    Route::get('accommodation/buildingwise-accommodation', 'Accommodation\AssignAccommodationController@BuildingwiseAccommodation')->name('resort.accommodation.BuildingwiseAccommodation');
    Route::post('accommodation/get-assigned-bed', 'Accommodation\AssignAccommodationController@GetAssignedBed')->name('resort.accommodation.GetAssignedBed');
    Route::post('accommodation/assign-accommodation-to-emp', 'Accommodation\AssignAccommodationController@AssignAccommodationToEmp')->name('resort.accommodation.AssignAccommodationToEmp');
    Route::post('accommodation/preview-accommodation', 'Accommodation\AssignAccommodationController@previewAccommodation')->name('resort.accommodation.previewAccommodation');
    Route::post('accommodation/get-accommodationwise-employee', 'Accommodation\AssignAccommodationController@GetAccmmodationwiseEmployee')->name('resort.accommodation.GetAccmmodationwiseEmployee');
    Route::post('accommodation/move-to-next', 'Accommodation\AssignAccommodationController@MoveToNext')->name('resort.accommodation.MoveToNext');

    Route::get('accommodation/housekeeping-request', 'Accommodation\HousekeepingRequestController@index')->name('resort.accommodation.HousekeepingRequest');
    Route::post('accommodation/housekeeping-request/eligible-services', 'Accommodation\HousekeepingRequestController@eligibleServices')->name('resort.accommodation.HousekeepingRequestEligibleServices');
    Route::get('accommodation/housekeeping-request/eligible-line-workers', 'Accommodation\HousekeepingRequestController@eligibleLineWorkers')->name('resort.accommodation.HousekeepingRequestEligibleLineWorkers');
    Route::post('accommodation/housekeeping-request/store', 'Accommodation\HousekeepingRequestController@store')->name('resort.accommodation.HousekeepingRequestStore');
    Route::get('accommodation/housekeeping-request/list', 'Accommodation\HousekeepingRequestController@list')->name('resort.accommodation.HousekeepingRequestList');


    Route::post('accommodation/hr-forward-to-hod-maintenance-request', 'Accommodation\MaintananceContorller@HrForwardToHODManitenanceRequest')->name('resort.accommodation.HrForwardToHODManitenanceRequest');

    Route::post('accommodation/hr-rejected-request', 'Accommodation\MaintananceContorller@HrRejeactedRequest')->name('resort.accommodation.HrRejeactedRequest');
    Route::post('accommodation/maintenance-request/forward-to-emp', 'Accommodation\AccommodationDashboardController@MainRequestForwordToEmp')->name('resort.accommodation.MainRequestForwordToEmp');

    Route::get('accommodation/maintenance-request/list', 'Accommodation\MaintananceContorller@MaintanaceRequestlist')->name('resort.accommodation.MaintanaceRequestlist');
    Route::get('accommodation/maintenance-request/on-hold', 'Accommodation\MaintananceContorller@MainRequestOnHold')->name('resort.accommodation.MainRequestOnHold');

    Route::get('accommodation/maintenance-request/details/{id}', 'Accommodation\MaintananceContorller@MainRequestDetails')->name('resort.accommodation.MainRequestDetails');
    Route::get('accommodation/maintenance-request/hold', 'Accommodation\MaintananceContorller@HoldMaintanaceRequest')->name('resort.accommodation.HoldMaintanaceRequest');

    Route::post('accommodation/hr-assign-to-emp', 'Accommodation\MaintananceContorller@HodAssignToEmp')->name('resort.accommodation.HodAssignToEmp');
    Route::get('accommodation/hod-main-request-details/{id}', 'Accommodation\MaintananceContorller@HODMainRequestDetails')->name('resort.accommodation.HODMainRequestDetails');

    Route::get('accommodation/maintanace-request/hod-hold/', 'Accommodation\MaintananceContorller@HODHoldMaintanaceRequest')->name('resort.accommodation.HODHoldMaintanaceRequest');
    Route::get('accommodation/maintanace-request/hod-list/', 'Accommodation\MaintananceContorller@HODMaintanaceRequestlist')->name('resort.accommodation.HODMaintanaceRequestlist');
    Route::get('accommodation/hod-assign-task-list/', 'Accommodation\MaintananceContorller@HODAssignTaskList')->name('resort.accommodation.HODAssignTaskList');

    Route::post('accommodation/unassign-item', 'Accommodation\InventoryController@UnassignItem')->name('resort.accommodation.UnassignItem');


    //Mataintanace Event
    Route::get('accommodation/event', 'Accommodation\EventController@index')->name('resort.accommodation.event');
    Route::get('accommodation/get/calender/data', 'Accommodation\EventController@getClanderData')->name('resort.accommodation.getClanderData');
    Route::get('accommodation/sidelist', 'Accommodation\EventController@Sidelist')->name('resort.accommodation.event.sidelist');
    // End of Accommodation


    //Payroll Module Start
    Route::get('payroll/configuration', 'Payroll\ConfigController@index')->name('payroll.configration');
    Route::get('payroll/export-service-charges', 'Payroll\ConfigController@exportServiceCharge')->name('export.service-charges');
    Route::post('payroll/import-service-charges', 'Payroll\ConfigController@importServiceCharge')->name('import.service-charges');
    Route::post('payroll/resort-service-charges-chart', 'Payroll\DashboardController@getServiceCharges')->name('chart.service-charges');
    Route::post('payroll/get-eligible-service-charge-employees', 'Payroll\PayrollController@getEligibleEmployees')->name('payroll.getEligibleEmployees');

    Route::post('payroll/earnings/submit', 'Payroll\ConfigController@storeEarnings')->name('earnings.submit');
    Route::get('payroll/earnings/download-template', 'Payroll\ConfigController@downloadEarningsTemplate')->name('allowances.download-template');
    Route::post('payroll/import-earnings', 'Payroll\ConfigController@importEarnings')->name('import.earnings');
    Route::get('payroll/deductions', 'Payroll\ConfigController@deductionsIndex')->name('deductions.index');
    Route::get('payroll/deductions/list', 'Payroll\ConfigController@getDeductions')->name('deductions.list');
    Route::post('payroll/deductions/submit', 'Payroll\ConfigController@storeDeductions')->name('deductions.submit');
    Route::get('payroll/deductions/download-template', 'Payroll\ConfigController@downloadDeductionTemplate')->name('deductions.download-template');
    Route::put('payroll/deductions/{id}', 'Payroll\ConfigController@updateDeduction')->name('deductions.update');
    Route::delete('payroll/deductions/{id}', 'Payroll\ConfigController@deleteDeduction')->name('deductions.delete');
    Route::post('payroll/import-deductions', 'Payroll\ConfigController@importDeductions')->name('import.deductions');
    Route::post('payroll/save-cutoff-day', 'Payroll\ConfigController@storeCutoffDay')->name('save.cutoff.day');
    // NPC pay scales (client CR item 8)
    Route::get('payroll/pay-scales', 'Payroll\PayScaleController@index')->name('payroll.pay-scales.index');
    Route::post('payroll/pay-scales/scale', 'Payroll\PayScaleController@saveScale')->name('payroll.pay-scales.save-scale');
    Route::post('payroll/pay-scales/step', 'Payroll\PayScaleController@saveStep')->name('payroll.pay-scales.save-step');
    Route::post('payroll/pay-scales/allowance', 'Payroll\PayScaleController@saveAllowance')->name('payroll.pay-scales.save-allowance');
    Route::delete('payroll/pay-scales/step/{id}', 'Payroll\PayScaleController@deleteStep')->name('payroll.pay-scales.delete-step');
    Route::delete('payroll/pay-scales/allowance/{id}', 'Payroll\PayScaleController@deleteAllowance')->name('payroll.pay-scales.delete-allowance');
    Route::post('payroll/pay-scales/assign', 'Payroll\PayScaleController@assign')->name('payroll.pay-scales.assign');
    Route::get('payroll/shopkeepers/create', 'Payroll\ShopkeeperController@create')->name('shopkeepers.create');
    Route::post('payroll/shopkeepers/submit', 'Payroll\ShopkeeperController@store')->name('shopkeepers.save');
    Route::get('payroll/shopkeepers', 'Payroll\ShopkeeperController@index')->name('shopkeepers.index');
    Route::get('payroll/shopkeepers/list','Payroll\ShopkeeperController@list')->name('shopkeepers.list');
    Route::get('payroll/shopkeepers/{id}/payments', 'Payroll\ShopkeeperController@payments')->name('resort.shopkeeper.payments');
    Route::get('payroll/shopkeepers/{id}/payments/list', 'Payroll\ShopkeeperController@paymentsList')->name('resort.shopkeeper.payments.list');
    Route::get('payroll/shopkeepers/{id}/payments/export', 'Payroll\ShopkeeperController@paymentsExport')->name('resort.shopkeeper.payments.export');
    Route::post('payroll/shopkeepers/payments/bulk-update-status', 'Payroll\ShopkeeperController@bulkUpdatePaymentStatus')->name('resort.shopkeeper.payments.bulkUpdateStatus');
    Route::put('payroll/shopkeepers/inlineUpdate/{id?}', 'Payroll\ShopkeeperController@inlineUpdate')->name('shopkeeper.inlineUpdate');
    Route::post('payroll/shopkeepers/{id}/switch', 'Payroll\ShopkeeperController@switchActive')->name('shopkeeper.switch');
    Route::delete('payroll/shopkeepers/destroy/{id?}', 'Payroll\ShopkeeperController@destroy')->name('shopkeeper.destroy');

    //Run Payroll
    Route::get('payroll/run-payroll', 'Payroll\PayrollController@index')->name('payroll.run');
    Route::get('/payroll/employees', 'Payroll\PayrollController@getEmployees')->name('payroll.employee.list');
    Route::post('/payroll/get-draft', 'Payroll\PayrollController@getDraftStepData')->name('get.payroll.draft');

    // run payroll step save start
    Route::post('/payroll/save-draft', 'Payroll\PayrollController@saveDraftPayroll')->name('payroll.save.draft');
    Route::post('/payroll/save-employees', 'Payroll\PayrollController@saveEmployeesToPayroll')->name('payroll.saveEmployees');
    Route::post('/payroll/save-attendance', 'Payroll\PayrollController@saveAttendanceToPayroll')->name('payroll.saveAttendance');
    Route::post('/payroll/save-attendance-note', 'Payroll\PayrollController@saveAttendanceNote')->name('payroll.saveAttendanceNote');
    Route::post('/payroll/save-service-charges', 'Payroll\PayrollController@saveServiceChargesToPayroll')->name('payroll.saveServiceCharges');
    Route::post('/payroll/save-deductions', 'Payroll\PayrollController@saveDeductionsToPayroll')->name('payroll.saveDeductions');
    Route::post('/payroll/save-reviews', 'Payroll\PayrollController@saveReviewsToPayroll')->name('payroll.saveReviews');
    Route::post('/payroll/save-summary', 'Payroll\PayrollController@saveSummaryToPayroll')->name('payroll.saveSummary');
    // G1: HR-entered amounts (who / when / why) — "Other" deductions, one-off extra payments, city ledger upload.
    Route::post('/payroll/entries/add', 'Payroll\PayrollController@addPayrollEntry')->name('payroll.entries.add');
    Route::post('/payroll/entries/remove', 'Payroll\PayrollController@removePayrollEntry')->name('payroll.entries.remove');
    Route::post('/payroll/entries/list', 'Payroll\PayrollController@listPayrollEntries')->name('payroll.entries.list');
    // N3: the Ramadan allowance HR confirms in the run.
    Route::post('/payroll/ramadan/list', 'Payroll\PayrollController@ramadanList')->name('payroll.ramadan.list');
    Route::post('/payroll/ramadan/save', 'Payroll\PayrollController@ramadanSave')->name('payroll.ramadan.save');
    Route::post('/payroll/ramadan/remove', 'Payroll\PayrollController@ramadanRemove')->name('payroll.ramadan.remove');
    Route::post('/payroll/ramadan/religion', 'Payroll\PayrollController@ramadanSetReligion')->name('payroll.ramadan.religion');
    Route::post('/payroll/ramadan/ask-hr', 'Payroll\PayrollController@ramadanAskHr')->name('payroll.ramadan.ask-hr');
    Route::get('/payroll/ramadan/missing-religion/{id}', 'Payroll\PayrollController@ramadanMissingReligion')->whereNumber('id')->name('payroll.ramadan.missing-religion');
    Route::post('/payroll/ramadan/summary', 'Payroll\PayrollController@ramadanSummary')->name('payroll.ramadan.summary');
    Route::post('/payroll/city-ledger', 'Payroll\PayrollController@uploadCityLedger')->name('payroll.cityLedger.upload');

    Route::post('payroll/fetch-time-attendance', 'Payroll\PayrollController@fetchTimeAttendance')->name('fetch.time.attendance');
    Route::post('payroll/fetch-service-charges', 'Payroll\PayrollController@fetchServiceCharge')->name('fetch.service.charge');
    Route::get('payroll/export-review/{payrollId}/{type}', 'Payroll\PayrollController@exportReview')->name('payroll.export.review');
    Route::post('payroll/fetch-staff-shop', 'Payroll\PayrollController@fetchStaffShop')->name('payroll.fetch.staffshop');
    Route::post('payroll/fetch-pension-ewt', 'Payroll\PayrollController@calculatePensionAndEWT')->name('payroll.calculate.pensionandewt');
    Route::post('payroll/fetch-advanced-recovery', 'Payroll\PayrollController@fetchAdvanceRecovery')->name('fetch.advance.recovery');
    Route::post('/payroll/total-amount-from-review', 'Payroll\PayrollController@fetchTotalPayrollAmount')->name('fetch.totalPayroll.data');
    Route::post('/payroll/send-for-approval', 'Payroll\PayrollController@sendForApproval')->name('payroll.send.approval');
    Route::get('/payroll/anomalies/{payroll_id}', 'Payroll\PayrollController@anomalies')->name('payroll.anomalies');
    Route::get('/payroll/statutory-export/{payroll_id}/{format}', 'Payroll\PayrollController@statutoryExport')->whereIn('format', ['bml', 'mira_ewt', 'mrps'])->name('payroll.statutory.export');
    Route::post('/payroll/approve', 'Payroll\PayrollController@approvePayroll')->name('payroll.approve');
    Route::post('/payroll/approval-status', 'Payroll\PayrollController@getApprovalStatus')->name('payroll.approval.status');

    Route::get('/payroll/view/{payroll_id}', 'Payroll\PayrollController@viewPayroll')->name('payroll.view');
    Route::get('/payroll/data/{payroll_id}', 'Payroll\PayrollController@getPayrollData')->name('payroll.getData');

    Route::get('/payroll/view-payroll', 'Payroll\DashboardController@viewPayrollData')->name('payroll.view.all');

    Route::get('/payroll/columns/{payroll_id}', 'Payroll\PayrollController@getPayrollColumns')->name('payroll.getColumns');

    Route::get('/payroll/activity-log/{payroll_id}', 'Payroll\PayrollController@getActivityLog')->name('payroll.getActivityLog');
    Route::get('/payroll/{payroll_id}/activity-log', 'Payroll\PayrollController@showActivityLog')->name('payroll.activity-log');
    Route::get('/payroll/notes/{payroll_id}', 'Payroll\PayrollController@getNotes')->name('payroll.getNotes');
    Route::get('/payroll/download/{payroll_id}', 'Payroll\PayrollController@downloadPayroll')->name('payroll.download');

    // §35 — Casual payroll run. The wizard's other steps (save-draft,
    // save-employees, save-attendance, save-deductions, save-reviews,
    // save-summary, send-for-approval, approve, view) reuse the routes
    // above as-is — see CasualPayrollController's docblock for why.
    Route::get('payroll/casual-run', 'Payroll\CasualPayrollController@index')->name('resort.casualPayroll.index');
    Route::get('payroll/casual-run/employees', 'Payroll\CasualPayrollController@getEmployees')->name('resort.casualPayroll.employees');
    Route::post('payroll/casual-run/fetch-time-attendance', 'Payroll\CasualPayrollController@fetchTimeAttendance')->name('resort.casualPayroll.fetchTimeAttendance');

    Route::get('payroll/pension', 'Payroll\PensionController@index')->name('payroll.pension.index');
    Route::get('payroll/ewt', 'Payroll\EWTController@index')->name('payroll.ewt.index');
    Route::get('payroll/pension/former-employees', 'Payroll\PensionController@formerEmployees')->name('payroll.pension.former-employees');
    Route::get('payroll/get-EWT-Data/{year}', 'Payroll\EWTController@getEWTData')->where('year', '[0-9]{4}')->name('payroll.ewt.getdata');
    Route::get('payroll/get-Pension-Data', 'Payroll\PensionController@getPensionData')->name('payroll.pension.getdata');
    Route::get('payroll/get-EWT-Data/former-employees/{year?}', 'Payroll\EWTController@getformerEmployeesEWTData')->name('payroll.ewt.getdata.former-employees');


    Route::get('payroll/payslip', 'Payroll\PayslipController@index')->name('payroll.payslip.index');
    Route::get('payroll/payslip/getEmployee', 'Payroll\PayslipController@getEmployees')->name('payslip.employee.list');

    Route::post('payroll/payslip/view', 'Payroll\PayslipController@viewPayslip')->name('payroll.payslip.view');
    Route::get('/payslip/show', 'Payroll\PayslipController@showPayslip')->name('payslip.show');
    Route::post('payroll/payslip/share', 'Payroll\PayslipController@sharePayslip')->name('payroll.payslip.share');
    Route::get('payroll/get-employee-details', 'Payroll\PayslipController@getEmployeeDetails')->name('employee.get.details');

    // Group cost sharing (client CR Part 2)
    Route::get('payroll/cost-sharing', 'Payroll\CostSplitController@index')->name('payroll.cost-split.index');
    Route::post('payroll/cost-sharing/save', 'Payroll\CostSplitController@save')->name('payroll.cost-split.save');
    Route::delete('payroll/cost-sharing/{id}', 'Payroll\CostSplitController@destroy')->whereNumber('id')->name('payroll.cost-split.destroy');

    Route::get('/final-settlement', 'Payroll\PayslipController@finalsettlement')->name('payroll.final.settlement');
    Route::post('/final-settlement/store','Payroll\PayslipController@store')->name('final.settlement.store');
    Route::get('/final-settlement/review/{finalsettlementID}', 'Payroll\PayslipController@review')->name('final.settlement.review');
    Route::post('/final-settlement/submit', 'Payroll\PayslipController@submit')->name('final.settlement.submit');
    Route::post('/final-settlement/approve', 'Payroll\PayslipController@approveFinalSettlement')->name('final.settlement.approve');
    Route::post('/final-settlement/approval-status', 'Payroll\PayslipController@getFinalSettlementApprovalStatus')->name('final.settlement.approval.status');
    Route::get('/final-settlement/list', 'Payroll\PayslipController@settlementList')->name('final.settlement.list');
    Route::get('/final-settlement/getdata', 'Payroll\PayslipController@getSettlements')->name('final.settlement.getdata');

     Route::get('payroll/shopkeeper/payment-consent/{employee_id}','Payroll\PaymentConsentController@index')->name('payroll.payment.consent');
    Route::post('payroll/shopkeeper/payment-consent/confirm','Payroll\PaymentConsentController@confirmPurchased')->name('payroll.payment.consent-confirm');

    // payroll dashboard chart
    Route::get('/payroll/ot-trend-data', 'Payroll\DashboardController@getOtTrendData')->name('payroll.otTrendData');
    Route::get('/payroll/getPayrollExpenseChart', 'Payroll\DashboardController@getPayrollExpenses')->name('payroll.getExpenses');
    Route::get('/payroll/getPayrollComaprision', 'Payroll\DashboardController@getPayrollComparison')->name('payroll.getPayrollComparison');
    Route::get('/payroll/payroll-distribution','Payroll\DashboardController@getPayrollDistribution')->name('payroll.distribution');
    Route::get('/payroll/payroll-distribution-department','Payroll\DashboardController@getDepartmentDistribution')->name('payroll.departmentDistribution');
    Route::get('/payroll/get-pension-chartdata','Payroll\DashboardController@getMonthlyPensionData')->name('payroll.getMonthlyPensionData');
    Route::get('/payroll/bank-cash-sheet/download/{id}', 'Payroll\PayrollController@downloadBankAndCashSheets')->name('payroll.bankcashsheet.download');
    Route::get('/payroll/ewt-tax-bracket-chart', 'Payroll\DashboardController@getTaxBracketDistribution')->name('payroll.ewtBracketChart');
    Route::get('/payroll/budget-comparison', 'Payroll\DashboardController@getBudgetComparison')->name('payroll.budgetComparison');

    //Payroll Module End


    // Perfromance Module Start
    Route::get('performance/configuration', 'Performance\ConfigurationController@index')->name('Performance.configuration');
    Route::get('performance/dashboard', 'Performance\PerformanceDashboardController@HR_Dashobard')->name('Performance.Hrdashboard');

    Route::get('performance/employees', 'Performance\PerformanceDashboardController@employeesIndex')->name('Performance.employees');
    Route::get('performance/employees/grid', 'Performance\PerformanceDashboardController@employeesGrid')->name('Performance.employees.grid');
    Route::get('performance/employees/list-data', 'Performance\PerformanceDashboardController@employeesListData')->name('Performance.employees.listData');
    Route::get('performance/employees/details/{id}', 'Performance\PerformanceDashboardController@employeeDetails')->name('Performance.employees.details');
    Route::get('performance/hod-dashboard', 'Performance\PerformanceDashboardController@Hod_dashboard')->name('Performance.HODdashboard');


    Route::post('performance/review-types', 'Performance\ConfigurationController@ReviewTypes')->name('Performance.config.ReviewTypes');
    Route::put('performance/review-types/inline-update/{id?}', 'Performance\ConfigurationController@inlineReviewTypesUpdate')->name('Performance.config.ReviewTypes.inlineUpdate');
    Route::delete('performance/review-types/destroy/{id?}', 'Performance\ConfigurationController@DestroyReviewTypes')->name('Performance.DestroyReviewTypes');

    // form Templete  Genrate
    Route::post('performance/template-form', 'Performance\ConfigurationController@PerformanceTemplateFormStore')->name('Performance.config.PerformanceTemplateFormStore');
    Route::get('performance/template-form/list', 'Performance\ConfigurationController@PerformanceTemplateFormList')->name('Performance.config.PerformanceTemplateFormList');
    Route::post('performance/template-form/update', 'Performance\ConfigurationController@PerformanceTemplateFormUpdate')->name('Performance.config.PerformanceTemplateFormUpdate');
    Route::get('performance//template-form/get/{id}', 'Performance\ConfigurationController@GetPerformanceTemplateForm')->name('Performance.config.GetPerformanceTemplateForm');
    Route::delete('performance/template-form/destroy/{id?}', 'Performance\ConfigurationController@DestroyPerformanceTemplateForm')->name('Performance.DestroyPerformanceTemplateForm');
    Route::post('performance/schedule-meeting-email', 'Performance\ConfigurationController@ScheduleMeetingEmail')->name('Performance.config.ScheduleMeetingEmail');


    Route::post('performance/ninty-day-peformance-form/store', 'Performance\ConfigurationController@NintyDayPeformanceFormStore')->name('Performance.config.NintyDayPeformanceFormStore');
    Route::get('performance/ninty-day-peformance-form/list', 'Performance\ConfigurationController@NitnyPerformanceFormList')->name('Performance.config.NintyPerformanceFormList');
    Route::get('performance/ninty-day-peformance-form/get/{id}', 'Performance\ConfigurationController@GetNintyPerformanceForm')->name('Performance.config.GetNintyPerformanceForm');
    Route::post('performance/ninty-day-peformance-form/update', 'Performance\ConfigurationController@NintyDayPerformanceFormUpdate')->name('Performance.config.NintyDayPerformanceFormUpdate');
    Route::delete('performance/ninty-day-peformance-form/destroy/{id?}', 'Performance\ConfigurationController@DestroyNintyDayPerformanceForm')->name('Performance.DestroyNintyDayPerformanceForm');

    Route::get('performance/professional-form/List', 'Performance\ConfigurationController@ProfessionalFormList')->name('Performance.config.ProfessionalFormList');
    Route::post('performance/professional-form/store', 'Performance\ConfigurationController@ProfessionalFormStore')->name('Performance.config.ProfessionalFormStore');
    Route::get('performance/professional-form/get/{id}', 'Performance\ConfigurationController@GetProfessionalForm')->name('Performance.config.GetProfessionalForm');
    Route::post('performance/professional-form/update', 'Performance\ConfigurationController@ProfessionalFormUpdate')->name('Performance.config.ProfessionalFormUpdate');
    Route::delete('performance/professional-form/destroy/{id?}', 'Performance\ConfigurationController@DestroyProfessionalForm')->name('Performance.DestroyProfessionalForm');


    Route::get('performance/meeting', 'Performance\PerformanceMeetingController@index')->name('Performance.Meeting.index');
    Route::get('performance/scheduled-meetings', 'Performance\PerformanceMeetingController@scheduledMeetings')->name('Performance.Meeting.scheduled');
    Route::get('performance/scheduled-meetings/calendar-data', 'Performance\PerformanceMeetingController@calendarData')->name('Performance.Meeting.calendarData');
    Route::get('performance/scheduled-meetings/sidebar', 'Performance\PerformanceMeetingController@meetingSidebar')->name('Performance.Meeting.sidebar');

    // Performance Review Flow
    Route::get('performance/my-reviews', 'Performance\ReviewController@mySelfReviews')->name('Performance.Review.mySelf');
    Route::get('performance/team-reviews', 'Performance\ReviewController@myTeamReviews')->name('Performance.Review.myTeam');
    Route::get('performance/review/self/{id}', 'Performance\ReviewController@showSelfReview')->name('Performance.Review.showSelf');
    Route::post('performance/review/self/{id}/submit', 'Performance\ReviewController@submitSelfReview')->name('Performance.Review.submitSelf');
    Route::get('performance/review/manager/{id}', 'Performance\ReviewController@showManagerReview')->name('Performance.Review.showManager');
    Route::post('performance/review/manager/{id}/submit', 'Performance\ReviewController@submitManagerReview')->name('Performance.Review.submitManager');
    Route::get('performance/review/gm-export/{id}', 'Performance\ReviewController@exportGmReview')->name('Performance.Review.gmExport');
    Route::get('performance/review/{id}/download-pdf', 'Performance\ReviewController@downloadCycleReviewPdf')->name('Performance.Review.downloadPdf');
    Route::get('performance/meetings-list', 'Performance\PerformanceMeetingController@meetingsList')->name('Performance.Meeting.list');
    Route::get('performance/meetings-list/data', 'Performance\PerformanceMeetingController@meetingsListData')->name('Performance.Meeting.listData');
    Route::get('performance/meetings-list/view/{id}', 'Performance\PerformanceMeetingController@meetingDetailPage')->name('Performance.Meeting.view');
    Route::post('performance/schedule-meeting-employee', 'Performance\PerformanceMeetingController@SendMeetingLink')->name('Performance.Meeting.ScheduleMeetingEmp');
    Route::post('performance/get-performance-employee', 'Performance\PerformanceMeetingController@GetPerformanceEmp')->name('Performance.Meeting.GetPerformanceEmp');

    Route::get('performance/kpi/create', 'Performance\KpiController@create')->name('Performance.kpi.create');
    Route::post('performance/kpi/store', 'Performance\KpiController@PerformanceKpiStore')->name('Performance.kpi.store');
    Route::get('performance/kpi/list', 'Performance\KpiController@KpiList')->name('Performance.kpi.KpiList');
    Route::get('performance/kpi/respond/{id}', 'Performance\KpiController@respond')->name('Performance.kpi.respond');
    Route::post('performance/kpi/respond/{id}', 'Performance\KpiController@storeResponse')->name('Performance.kpi.storeResponse');
    Route::post('performance/kpi/approve/{id}', 'Performance\KpiController@approve')->name('Performance.kpi.approve');
    Route::post('performance/kpi/reject/{id}', 'Performance\KpiController@reject')->name('Performance.kpi.reject');
    Route::get('performance/kpi/show/{id}', 'Performance\KpiController@show')->name('Performance.kpi.show');
    Route::get('performance/kpi/view/{id}', 'Performance\KpiController@viewPage')->name('Performance.kpi.view');
    Route::get('performance/kpi/config', 'Performance\KpiController@kpiConfig')->name('Performance.kpi.config');
    Route::post('performance/kpi/config/{id}', 'Performance\KpiController@updateKpiConfig')->name('Performance.kpi.configUpdate');
    Route::get('performance/kpi/edit/{id}', 'Performance\KpiController@edit')->name('Performance.kpi.edit');
    Route::post('performance/kpi/update/{id}', 'Performance\KpiController@updateKpi')->name('Performance.kpi.update');
    Route::delete('performance/kpi/destroy/{id}', 'Performance\KpiController@destroyKpi')->name('Performance.kpi.destroy');
    Route::get('performance/bonus-configuration', 'Performance\BonusConfigController@index')->name('Performance.bonusConfig');
    Route::post('performance/bonus-configuration/update', 'Performance\BonusConfigController@update')->name('Performance.bonusConfig.update');
    Route::post('performance/kpi/view/{id}/actual', 'Performance\KpiController@storeActual')->name('Performance.kpi.storeActual');
    Route::delete('performance/kpi/actual/{id}', 'Performance\KpiController@destroyActual')->name('Performance.kpi.destroyActual');

    Route::get('performance/cycle', 'Performance\CycleController@index')->name('Performance.cycle');
    Route::get('performance/cycle/view/{id}', 'Performance\CycleController@viewCycle')->name('Performance.cycle.view');
    Route::post('performance/cycle/{id}/attach-template', 'Performance\CycleController@attachTemplate')->name('Performance.cycle.attachTemplate');
    Route::get('performance/cycle/analytics/{id}', 'Performance\CycleController@cycleAnalytics')->name('Performance.cycle.analytics');

    // PIP & PDP
    Route::get('performance/pip', 'Performance\PipPdpController@pipIndex')->name('Performance.pip.index');
    Route::post('performance/pip/store', 'Performance\PipPdpController@pipStore')->name('Performance.pip.store');
    Route::delete('performance/pip/{id}', 'Performance\PipPdpController@pipDestroy')->name('Performance.pip.destroy');
    Route::post('performance/pip/{id}/archive', 'Performance\PipPdpController@pipArchive')->name('Performance.pip.archive');
    Route::post('performance/pip/{id}/restore', 'Performance\PipPdpController@pipRestore')->name('Performance.pip.restore');
    Route::get('performance/pip/{id}/view', 'Performance\PipPdpController@pipView')->name('Performance.pip.view');
    Route::post('performance/pip/{id}/submit', 'Performance\PipPdpController@pipSubmit')->name('Performance.pip.submit');
    Route::get('performance/pip/{id}/file/{field}', 'Performance\PipPdpController@pipFile')->name('Performance.pip.file');
    Route::get('performance/pip/{id}/download-pdf', 'Performance\PipPdpController@pipDownloadPdf')->name('Performance.pip.downloadPdf');
    Route::get('performance/pdp', 'Performance\PipPdpController@pdpIndex')->name('Performance.pdp.index');
    Route::post('performance/pdp/store', 'Performance\PipPdpController@pdpStore')->name('Performance.pdp.store');
    Route::delete('performance/pdp/{id}', 'Performance\PipPdpController@pdpDestroy')->name('Performance.pdp.destroy');
    Route::post('performance/pdp/{id}/archive', 'Performance\PipPdpController@pdpArchive')->name('Performance.pdp.archive');
    Route::post('performance/pdp/{id}/restore', 'Performance\PipPdpController@pdpRestore')->name('Performance.pdp.restore');
    Route::get('performance/pdp/{id}/view', 'Performance\PipPdpController@pdpView')->name('Performance.pdp.view');
    Route::post('performance/pdp/{id}/submit', 'Performance\PipPdpController@pdpSubmit')->name('Performance.pdp.submit');
    Route::get('performance/pdp/{id}/file/{field}', 'Performance\PipPdpController@pdpFile')->name('Performance.pdp.file');
    Route::get('performance/pdp/{id}/download-pdf', 'Performance\PipPdpController@pdpDownloadPdf')->name('Performance.pdp.downloadPdf');
    Route::get('performance/create', 'Performance\CycleController@create')->name('Performance.create');

    Route::get('performance-cycle/fetch-employees', 'Performance\CycleController@CycleFetchEmployees')->name('Performance.cycle.FetchEmployees');
    Route::post('performance-cycle/fetch-template', 'Performance\CycleController@CycleFetchTemplate')->name('Performance.cycle.Template');
    Route::post('performance-cycle/store', 'Performance\CycleController@CycleStore')->name('Performance.cycle.store');
    Route::delete('performance-cycle/destroy/{id?}', 'Performance\CycleController@Destroy')->name('Performance.cycle.destory');

    Route::get('performance/monthly-check-in', 'Performance\MonthlyCheckingController@index')->name('Performance.MonltyCheckIn');
    Route::get('performance/monthly-check-in/create', 'Performance\MonthlyCheckingController@create')->name('Performance.CreateMonltyCheckIn');
    Route::post('performance/monthly-check-in/store', 'Performance\MonthlyCheckingController@MonltyCheckInStore')->name('Performance.MonltyCheckInStore');
    Route::get('performance/monthly-check-in/get-employee-details', 'Performance\MonthlyCheckingController@GetEmployeeDetails')->name('Performance.GetEmployeeDetailsMonthlyChecking');
    Route::get('performance/monthly-check-in/details/{id}', 'Performance\MonthlyCheckingController@GetMonthlyCheckInDetails')->name('Performance.GetMonthlyCheckInDetails');
    Route::get('performance/monthly-check-in/details-page-list', 'Performance\MonthlyCheckingController@MonltyCheckInDetailsPageList')->name('Performance.MonltyCheckInDetailsPageList');

    Route::post('performance/monthly-check-in/schedule-request', 'Performance\MonthlyCheckingController@scheduleRequest')->name('Performance.MonltyCheckIn.scheduleRequest');
    Route::get('performance/monthly-check-in/approved-list', 'Performance\MonthlyCheckingController@approvedList')->name('Performance.MonltyCheckIn.approvedList');
    Route::post('performance/monthly-check-in/employee-approve/{id}', 'Performance\MonthlyCheckingController@employeeApprove')->name('Performance.MonltyCheckIn.employeeApprove');
    Route::post('performance/monthly-check-in/employee-reject/{id}', 'Performance\MonthlyCheckingController@employeeReject')->name('Performance.MonltyCheckIn.employeeReject');
    Route::post('performance/monthly-check-in/finalize/{id}', 'Performance\MonthlyCheckingController@finalize')->name('Performance.MonltyCheckIn.finalize');
    Route::post('performance/monthly-check-in/reinitiate/{id}', 'Performance\MonthlyCheckingController@reinitiate')->name('Performance.MonltyCheckIn.reinitiate');
    Route::get('performance/monthly-check-in/history', 'Performance\MonthlyCheckingController@history')->name('Performance.MonltyCheckIn.history');
    Route::get('performance/monthly-check-in/history-data', 'Performance\MonthlyCheckingController@historyData')->name('Performance.MonltyCheckIn.historyData');
    Route::get('performance/monthly-check-in/employee-pending', 'Performance\MonthlyCheckingController@employeePending')->name('Performance.MonltyCheckIn.employeePending');



    // Perfromance Module End


    // People and Relation (Disiciplinery)
    Route::get('grievance-and-disciplinary/configuration', 'GrievanceAndDisciplinery\ConfigurationController@index')->name('GrievanceAndDisciplinery.config.index');
    Route::get('grievance-and-disciplinary/followup-actions/list', 'GrievanceAndDisciplinery\ConfigurationController@FollowUpActionList')->name('GrievanceAndDisciplinery.config.FollowUpActionList');
    Route::post('grievance-and-disciplinary/followup-actions/store', 'GrievanceAndDisciplinery\ConfigurationController@FollowUpActionStore')->name('GrievanceAndDisciplinery.config.FollowUpActionStore');
    Route::put('grievance-and-disciplinary/followup-actions/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@FollowUpActionInlineUpdate')->name('GrievanceAndDisciplinery.config.FollowUpActionInlineUpdate');
    Route::delete('grievance-and-disciplinary/followup-actions/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@FollowUpActionDestroy')->name('GrievanceAndDisciplinery.config.FollowUpActionDestroy');

    Route::get('grievance-and-disciplinary', 'GrievanceAndDisciplinery\ConfigurationController@IndexDisciplineryCategory')->name('GrievanceAndDisciplinery.config.Disciplineryindex');
    Route::post('grievance-and-disciplinary/disciplinery-category/store', 'GrievanceAndDisciplinery\ConfigurationController@StoreDisciplineryCategory')->name('GrievanceAndDisciplinery.config.Disciplinerystore');
    Route::put('grievance-and-disciplinary/disciplinery-category/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryCategoryinlineUpdate')->name('GrievanceAndDisciplinery.config.DisciplineryCategoryinlineUpdate');
    Route::delete('grievance-and-disciplinary/disciplinery-category/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryCategoryDestory')->name('GrievanceAndDisciplinery.config.DisciplineryCategoryDestory');

    Route::get('grievance-and-disciplinary/offenses', 'GrievanceAndDisciplinery\ConfigurationController@IndexOffenses')->name('GrievanceAndDisciplinery.config.Offensesindex');
    Route::post('grievance-and-disciplinary/offenses/add', 'GrievanceAndDisciplinery\ConfigurationController@StoreOffenses')->name('GrievanceAndDisciplinery.config.StoreOffenses');
    Route::put('grievance-and-disciplinary/offenses/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@OffensesinlineUpdate')->name('GrievanceAndDisciplinery.config.OffensesinlineUpdate');
    Route::delete('grievance-and-disciplinary/offenses/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@OffensesDestory')->name('GrievanceAndDisciplinery.config.OffensesDestory');

    Route::post('grievance-and-disciplinary/offenses/get-categories', 'GrievanceAndDisciplinery\ConfigurationController@GetCategoryOffenses')->name('GrievanceAndDisciplinery.config.GetCategoryOffenses');

    Route::post('grievance-and-disciplinary/action/store', 'GrievanceAndDisciplinery\ConfigurationController@ActionStore')->name('GrievanceAndDisciplinery.config.ActionStore');
    Route::get('grievance-and-disciplinary/action/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexAction')->name('GrievanceAndDisciplinery.config.IndexAction');
    Route::put('grievance-and-disciplinary/action/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@ActioninlineUpdate')->name('GrievanceAndDisciplinery.config.ActioninlineUpdate');
    Route::delete('grievance-and-disciplinary/action/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@ActionDestory')->name('GrievanceAndDisciplinery.config.ActionDestory');

    Route::get('grievance-and-disciplinary/severity/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexSeverity')->name('GrievanceAndDisciplinery.config.IndexSeverity');
    Route::post('grievance-and-disciplinary/severity/store', 'GrievanceAndDisciplinery\ConfigurationController@SeverityStore')->name('GrievanceAndDisciplinery.config.SeverityStore');
    Route::put('grievance-and-disciplinary/severity/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@SeverityInlineUpdate')->name('GrievanceAndDisciplinery.config.SeverityinlineUpdate');
    Route::delete('grievance-and-disciplinary/severity/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@SeverityDestory')->name('GrievanceAndDisciplinery.config.SeverityDestory');

    Route::post('grievance-and-disciplinary/code-of-conduct', 'GrievanceAndDisciplinery\ConfigurationController@CodeOfCounduct')->name('GrievanceAndDisciplinery.config.CodeOfCounduct');
    Route::get('grievance-and-disciplinary/code-of-conduct/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexCodeOfCounduct')->name('GrievanceAndDisciplinery.config.IndexCodeOfCounduct');
    Route::post('grievance-and-disciplinary/code-of-conduct/update', 'GrievanceAndDisciplinery\ConfigurationController@CodeOfCounductUpdate')->name('GrievanceAndDisciplinery.config.CodeOfCounductUpdate');
    Route::delete('grievance-and-disciplinary/code-of-conduct/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@CodeOfConductDestory')->name('GrievanceAndDisciplinery.config.CodeOfConductDestory');
    Route::post('grievance-and-disciplinary/discriplinery-approval-role', 'GrievanceAndDisciplinery\ConfigurationController@DiscriplineryApprovalRole')->name('GrievanceAndDisciplinery.config.DiscriplineryApprovalRole');

    Route::post('grievance-and-disciplinary/latter-templete/store', 'GrievanceAndDisciplinery\ConfigurationController@LatterTemletestore')->name('GrievanceAndDisciplinery.config.LatterTemletestore');
    Route::get('grievance-and-disciplinary/latter-templete/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexLatterTemplete')->name('GrievanceAndDisciplinery.config.IndexLatterTemplete');
    Route::get('grievance-and-disciplinary/latter-templete/edit/{id}', 'GrievanceAndDisciplinery\ConfigurationController@LatterTempleteEdit')->name('GrievanceAndDisciplinery.config.LatterTempleteEdit');
    Route::delete('grievance-and-disciplinary/latter-templete/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@LatterTempleteDestory')->name('GrievanceAndDisciplinery.config.LatterTempleteDestory');

    Route::post('grievance-and-disciplinary/disciplinary-committees', 'GrievanceAndDisciplinery\ConfigurationController@DisciplinaryCommittees')->name('GrievanceAndDisciplinery.config.DisciplinaryCommittees');
    Route::get('grievance-and-disciplinary/disciplinary-committees/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexDisciplinaryCommittees')->name('GrievanceAndDisciplinery.config.IndexDisciplinaryCommittees');
    Route::put('grievance-and-disciplinary/disciplinary-committees/update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@CommitteeinlineUpdate')->name('GrievanceAndDisciplinery.config.CommitteeinlineUpdate');
    Route::delete('grievance-and-disciplinary/disciplinary-committees/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@DisciplinaryCommitteesDestory')->name('GrievanceAndDisciplinery.config.DisciplinaryCommitteesDestory');
    Route::post('grievance-and-disciplinary/investing-hearing-templete/store', 'GrievanceAndDisciplinery\ConfigurationController@InvestingHearingTempleteStore')->name('GrievanceAndDisciplinery.config.InvestingHearingTempleteStore');


    Route::get('grievance-and-disciplinary/code-of-conduct', 'GrievanceAndDisciplinery\ConfigurationController@CodeOfConduct')->name('GrievanceAndDisciplinery.config.CodeOfConduct');

    Route::post('grievance-and-disciplinary/delegation-rules/store', 'GrievanceAndDisciplinery\ConfigurationController@DelegationRulesStore')->name('GrievanceAndDisciplinery.config.DelegationRulesStore');
    Route::get('grievance-and-disciplinary/index-disciplinary-delegation-rule', 'GrievanceAndDisciplinery\ConfigurationController@IndexDisciplinaryDelegationRule')->name('GrievanceAndDisciplinery.config.IndexDisciplinaryDelegationRule');
    Route::put('grievance-and-disciplinary/disciplinery-delegation-rule/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryDeletgationRuleinlineUpdate')->name('GrievanceAndDisciplinery.config.DisciplineryDeletgationRuleinlineUpdate');
    Route::delete('grievance-and-disciplinary/disciplinery-delegation-rule/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryDeletegationRuleDestory')->name('GrievanceAndDisciplinery.config.DisciplineryDeletegationRuleDestory');

    Route::post('grievance-and-disciplinary/disciplinery-appeal-type-wise-data', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryAppealTypeWiseData')->name('GrievanceAndDisciplinery.config.DisciplineryAppealTypeWiseData');
    Route::post('grievance-and-disciplinary/disciplinary-appeal/store', 'GrievanceAndDisciplinery\ConfigurationController@DisciplinaryAppealStore')->name('GrievanceAndDisciplinery.config.DisciplinaryAppealStore');
    Route::post('grievance-and-disciplinary/right-to-be-accompanied', 'GrievanceAndDisciplinery\ConfigurationController@RightToBeAccompanied')->name('GrievanceAndDisciplinery.config.RightToBeAccompanied');

    Route::get('grievance-and-disciplinary/index-grievance-category', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceCategory')->name('GrievanceAndDisciplinery.config.IndexGrievanceCategory');
    Route::post('grievance-and-disciplinary/category-grievance/store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCategoryStore')->name('GrievanceAndDisciplinery.config.GrievanceCategoryStore');
    Route::put('grievance-and-disciplinary/category-grievance/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCategorinlineUpdate')->name('GrievanceAndDisciplinery.config.GrievanceCategorinlineUpdate');
    Route::delete('grievance-and-disciplinary/category-grievance/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCategoryDestory')->name('GrievanceAndDisciplinery.config.GrievanceCategoryDestory');

    Route::post('grievance-and-disciplinary/grievance-sub-category/store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceSubCategoryStore')->name('GrievanceAndDisciplinery.config.GrievanceSubCategoryStore');
    Route::get('grievance-and-disciplinary/grievance-sub-category/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceSubCategory')->name('GrievanceAndDisciplinery.config.IndexGrievanceSubCategory');
    Route::put('grievance-and-disciplinary/grievance-sub-category/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceSubCategorinlineUpdate')->name('GrievanceAndDisciplinery.config.GrievanceSubCategorinlineUpdate');
    Route::delete('grievance-and-disciplinary/grievance-sub-category/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceSubCategoryDestory')->name('GrievanceAndDisciplinery.config.GrievanceSubCategoryDestory');

    Route::post('grievance-and-disciplinary/grievance-category/GrievanceCategoryWiseSubCategoryData', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCategoryWiseSubCategoryData')->name('GrievanceAndDisciplinery.config.GrievanceCategoryWiseSubCategoryData');
    Route::post('grievance-and-disciplinary/grievance-category/store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCatAndSubCategoryStore')->name('GrievanceAndDisciplinery.config.GrievanceCatAndSubCategoryStore');
    Route::get('grievance-and-disciplinary/grievance-category/index', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceCatAndSubCategory')->name('GrievanceAndDisciplinery.config.IndexGrievanceCatAndSubCategory');
    Route::put('grievance-and-disciplinary/grievance-category/inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCatAndSubCategoryinlineUpdate')->name('GrievanceAndDisciplinery.config.GrievanceCatAndSubCategoryinlineUpdate');
    Route::delete('grievance-and-disciplinary/grievance-category/destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCatAndSubCategoryDestory')->name('GrievanceAndDisciplinery.config.GrievanceCatAndSubCategoryDestory');

   Route::post('grievance-and-disciplinary/grievance-delegation-rule-store',  'GrievanceAndDisciplinery\ConfigurationController@GrieDelegationRuleStore')->name('GrievanceAndDisciplinery.config.GrieDelegationRuleStore');
    Route::get('grievance-and-disciplinary/index-grievance-delegation-rule', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceDelegationRule')->name('GrievanceAndDisciplinery.config.IndexGrievanceDelegationRule');
    Route::put('grievance-and-disciplinary/grievance-delegation-rule-inline-update/{id?}','GrievanceAndDisciplinery\ConfigurationController@GrievanceDelegeationRuleinlineUpdate')->name('GrievanceAndDisciplinery.config.GrievanceDelegeationRuleinlineUpdate');
    Route::delete('grievance-and-disciplinary/grievance-delegation-rule-destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceDelegeationRuleDestory')->name('GrievanceAndDisciplinery.config.GrievanceDelegeationRuleDestory');
    Route::post('grievance-and-disciplinary/grievance-right-to-be-accompanied', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceRightToBeAccompanied')->name('GrievanceAndDisciplinery.config.GrievanceRightToBeAccompanied');

    Route::post('grievance-and-disciplinary/grievance-non-retaliation', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceNonRetaliation')->name('GrievanceAndDisciplinery.config.GrievanceNonRetaliation');
    Route::post('grievance-and-disciplinary/grievance-appeal-store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceAppealStore')->name('GrievanceAndDisciplinery.config.GrievanceAppealStore');
    Route::post('grievance-and-disciplinary/grievance-template-store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceTempleteStore')->name('GrievanceAndDisciplinery.config.GrievanceTempleteStore');
    Route::get('grievance-and-disciplinary/index-grievance-template', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceTemplete')->name('GrievanceAndDisciplinery.config.IndexGrievanceTemplete');
    Route::post('grievance-and-disciplinary/grievance-template-edit', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceTempleteEdit')->name('GrievanceAndDisciplinery.config.GrievanceTempleteEdit');
    Route::delete('grievance-and-disciplinary/grievance-template-destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrivanceTempleteDestory')->name('GrievanceAndDisciplinery.config.grivanceTempleteDestory');

     Route::post('grievance-and-disciplinary/grievance-resolution-timeline-store', 'GrievanceAndDisciplinery\ConfigurationController@GrivanceResoultionTimeLineStore')->name('GrievanceAndDisciplinery.config.GrivanceResoultionTimeLineStore');
    Route::post('grievance-and-disciplinary/grievance-escalation-store', 'GrievanceAndDisciplinery\ConfigurationController@GrivanceEscaltionStore')->name('GrievanceAndDisciplinery.config.GrivanceEscaltionStore');
    Route::get('grievance-and-disciplinary/index-grievance-escalation', 'GrievanceAndDisciplinery\ConfigurationController@IndexGrievanceEscaltion')->name('GrievanceAndDisciplinery.config.IndexGrievanceEscaltion');
    Route::put('grievance-and-disciplinary/grievance-escalation-inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceEscalationinlineUpdate')->name('GrievanceAndDisciplinery.config.GrievanceEscalationinlineUpdate');
    Route::delete('grievance-and-disciplinary/grievance-escalation-destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceEscalationDestory')->name('GrievanceAndDisciplinery.config.GrievanceEscalationDestory');


Route::post('grievance-and-disciplinary/grievance-committee-store', 'GrievanceAndDisciplinery\ConfigurationController@GrievanceCommitteeStore')->name('GrievanceAndDisciplinery.config.GrievanceCommitteeStore');
    Route::get('grievance-and-disciplinary/grievance-committee-index', 'GrievanceAndDisciplinery\ConfigurationController@GrivanceCommitteeIndex')->name('GrievanceAndDisciplinery.config.GrivanceCommitteeIndex');
    Route::put('grievance-and-disciplinary/grievance-committee-inline-update/{id?}', 'GrievanceAndDisciplinery\ConfigurationController@GrivanceCommitteeinlineUpdate')->name('GrievanceAndDisciplinery.config.GrivanceCommitteeinlineUpdate');
    Route::delete('grievance-and-disciplinary/grievance-committees-destroy/{id}', 'GrievanceAndDisciplinery\ConfigurationController@GrivevanceCommitteesDestory')->name('GrievanceAndDisciplinery.config.GrivevanceCommitteesDestory');



    Route::get('grievance-and-disciplinary/grievance-index', 'GrievanceAndDisciplinery\GrivanceController@GrivanceIndex')->name('GrievanceAndDisciplinery.grivance.GrivanceIndex')->withoutMiddleware('checkResortPermission'); // W2-F: the controller checks the page tick OR committee membership
    Route::post('grievance-and-disciplinary/anonymous-status', 'GrievanceAndDisciplinery\GrivanceController@anonymousStatus')->middleware('throttle:10,1')->name('GrievanceAndDisciplinery.grivance.anonymousStatus');
    Route::get('grievance-and-disciplinary/create-grievance', 'GrievanceAndDisciplinery\GrivanceController@CreateGrivance')->name('GrievanceAndDisciplinery.grivance.CreateGrivance');
    Route::post('grievance-and-disciplinary/grievance-submit-store', 'GrievanceAndDisciplinery\GrivanceController@GrievanceSubmiteStore')->name('GrievanceAndDisciplinery.grivance.GrievanceSubmiteStore');
    Route::get('grievance-and-disciplinary/get-employee-details', 'GrievanceAndDisciplinery\GrivanceController@GetEmployeeDetails')->name('GrievanceAndDisciplinery.grivance.GetEmployeeDetails');
    Route::get('grievance-and-disciplinary/investigation/{id}', 'GrievanceAndDisciplinery\GrivanceController@InvestigationReport')->name('GrievanceAndDisciplinery.config.Investigation');
    Route::post('grievance-and-disciplinary/investigation-report-store', 'GrievanceAndDisciplinery\GrivanceController@InvestigationReportStore')->name('GrievanceAndDisciplinery.grivance.InvestigationReportStore');
    Route::delete('grievance-and-disciplinary/grievance-destroy/{id}', 'GrievanceAndDisciplinery\GrivanceController@GrivnanceDestory')->name('GrievanceAndDisciplinery.grivance.DestroyGrivance');   // own name: a duplicate name broke route:cache

    Route::post('grievance-and-disciplinary/request-identity', 'GrievanceAndDisciplinery\GrivanceController@RequestIdentity')->name('GrievanceAndDisciplinery.grivance.RequestIdentity');
    Route::get('grievance-and-disciplinary/investigation-info/{id}', 'GrievanceAndDisciplinery\GrivanceController@Investigationinfo')->name('GrievanceAndDisciplinery.config.Investigationinfo');


    Route::post('grievance-and-disciplinary/request-for-statement', 'GrievanceAndDisciplinery\GrivanceController@RequestForStatement')->name('GrievanceAndDisciplinery.grivance.RequestForStatement');
    Route::get('grievance-and-disciplinary/get-grivance-sub-cat', 'GrievanceAndDisciplinery\GrivanceController@GetGrivanceSubCat')->name('GrievanceAndDisciplinery.grivance.GetGrivanceSubCat');
    Route::delete('grievance-and-disciplinary/get-grivance/{id}', 'GrievanceAndDisciplinery\GrivanceController@GrivnanceDestory')->name('GrievanceAndDisciplinery.grivance.DeleteGrivance');
    Route::get('grievance-and-disciplinary/{id}/download-report-pdf', 'GrievanceAndDisciplinery\GrivanceController@downloadGrievanceReportPdf')->name('GrievanceAndDisciplinery.grivance.downloadReportPdf');


    Route::post('mark/as-read', 'SitesettignsController@NotificationMark')->name('resort.Mark.Notification');
    Route::get('mark/notification-list', 'SitesettignsController@NotificationList')->name('resort.Mark.NotificationList');
    Route::delete('notification/notification-destroy/{id}', 'SitesettignsController@NotificationDestory')->name('resort.Mark.NotificationDestory');

    /*** My Tasks (F6) — TaskController scopes every task to its assignee / creator / HR ***/
    Route::get('tasks', 'TaskController@index')->name('resort.tasks.index');
    Route::post('tasks', 'TaskController@store')->name('resort.tasks.store');
    Route::post('tasks/{id}/complete', 'TaskController@complete')->name('resort.tasks.complete');
    Route::post('tasks/{id}/comment', 'TaskController@comment')->name('resort.tasks.comment');
    Route::post('tasks/{id}/status', 'TaskController@updateStatus')->name('resort.tasks.status');

    /*** Wave B (Phase 2 module gaps) ***/
    // Unified calendar (stored events from calendar:sync) + RSVP to org events.
    Route::get('calendar', 'Calendar\CalendarController@index')->name('resort.calendar.index');
    Route::get('calendar/events', 'Calendar\CalendarController@events')->name('resort.calendar.events');
    Route::post('calendar/events/{eventId}/rsvp', 'Calendar\CalendarController@rsvp')->whereNumber('eventId')->name('resort.calendar.rsvp');
    // Scheduled report distribution + archive of past runs.
    Route::get('report/schedules', 'Reports\ReportScheduleController@index')->name('resort.report.schedules.index');
    Route::post('report/schedules', 'Reports\ReportScheduleController@store')->name('resort.report.schedules.store');
    Route::post('report/schedules/{id}/toggle', 'Reports\ReportScheduleController@toggle')->whereNumber('id')->name('resort.report.schedules.toggle');
    Route::post('report/schedules/{id}/run', 'Reports\ReportScheduleController@runNow')->whereNumber('id')->name('resort.report.schedules.run');
    Route::delete('report/schedules/{id}', 'Reports\ReportScheduleController@destroy')->whereNumber('id')->name('resort.report.schedules.destroy');
    Route::get('report/archive/{runId}/download', 'Reports\ReportScheduleController@download')->whereNumber('runId')->name('resort.report.schedules.download');
    // Employee → HR tickets with SLA timers.
    Route::get('hr-tickets', 'Support\HrTicketController@index')->name('resort.hr_tickets.index');
    Route::post('hr-tickets', 'Support\HrTicketController@store')->name('resort.hr_tickets.store');
    Route::post('hr-tickets/{id}/reply', 'Support\HrTicketController@reply')->whereNumber('id')->name('resort.hr_tickets.reply');
    Route::post('hr-tickets/{id}/resolve', 'Support\HrTicketController@resolve')->whereNumber('id')->name('resort.hr_tickets.resolve');
    Route::post('hr-tickets/{id}/triage', 'Support\HrTicketController@triage')->whereNumber('id')->name('resort.hr_tickets.triage');
    // Leave: typed transfer / ticket booking requests.
    Route::get('leave/travel-requests', 'Leave\LeaveTravelRequestController@index')->name('leave.travel_requests.index');
    Route::post('leave/travel-requests', 'Leave\LeaveTravelRequestController@store')->name('leave.travel_requests.store');
    Route::post('leave/travel-requests/{id}/decide', 'Leave\LeaveTravelRequestController@decide')->whereNumber('id')->name('leave.travel_requests.decide');
    Route::get('leave/travel-requests/employee/{employeeId}', 'Leave\LeaveTravelRequestController@forEmployee')->whereNumber('employeeId')->name('leave.travel_requests.employee');


    // Grievance Appeals — Phase 2 of the appeals workflow.
    Route::get('grievance-and-disciplinary/appeals',                   'GrievanceAndDisciplinery\GrievanceAppealController@index')->name('GrievanceAndDisciplinery.Appeals.Index');
    Route::get('grievance-and-disciplinary/appeals/list',              'GrievanceAndDisciplinery\GrievanceAppealController@list')->name('GrievanceAndDisciplinery.Appeals.List');
    Route::get('grievance-and-disciplinary/appeals/{id}',              'GrievanceAndDisciplinery\GrievanceAppealController@show')->name('GrievanceAndDisciplinery.Appeals.Show');
    Route::post('grievance-and-disciplinary/appeals/store',            'GrievanceAndDisciplinery\GrievanceAppealController@store')->name('GrievanceAndDisciplinery.Appeals.Store');
    Route::post('grievance-and-disciplinary/appeals/{id}/hearing',     'GrievanceAndDisciplinery\GrievanceAppealController@storeHearing')->name('GrievanceAndDisciplinery.Appeals.StoreHearing');
    Route::post('grievance-and-disciplinary/appeals/{id}/hearing-status','GrievanceAndDisciplinery\GrievanceAppealController@updateHearingStatus')->name('GrievanceAndDisciplinery.Appeals.UpdateHearingStatus');
    Route::post('grievance-and-disciplinary/appeals/{id}/decide',      'GrievanceAndDisciplinery\GrievanceAppealController@decide')->name('GrievanceAndDisciplinery.Appeals.Decide');
    Route::post('grievance-and-disciplinary/appeals/{id}/withdraw',    'GrievanceAndDisciplinery\GrievanceAppealController@withdraw')->name('GrievanceAndDisciplinery.Appeals.Withdraw');

    Route::get('grievance-and-disciplinary/disciplinary-index', 'GrievanceAndDisciplinery\DisciplinaryController@DisciplinaryIndex')->name('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex');
    Route::get('grievance-and-disciplinary/create-disciplinary', 'GrievanceAndDisciplinery\DisciplinaryController@CreateDisciplinary')->name('GrievanceAndDisciplinery.Disciplinary.CreateDisciplinary');
    Route::post('grievance-and-disciplinary/get-category-wise-offence', 'GrievanceAndDisciplinery\DisciplinaryController@GetCategoryWiseOffence')->name('GrievanceAndDisciplinery.Disciplinary.GetCategoryWiseOffence');
    Route::post('grievance-and-disciplinary/get-offence-defaults', 'GrievanceAndDisciplinery\DisciplinaryController@GetOffenceDefaults')->name('GrievanceAndDisciplinery.Disciplinary.GetOffenceDefaults');
    Route::post('grievance-and-disciplinary/key-personnel', 'GrievanceAndDisciplinery\ConfigurationController@KeyPersonnel')->name('GrievanceAndDisciplinery.config.KeyPersonnel');

    // Disciplinary Module start

      Route::post('grievance-and-disciplinary/disciplinary/store', 'GrievanceAndDisciplinery\DisciplinaryController@StoreDisciplinary')->name('GrievanceAndDisciplinery.Disciplinary.StoreDisciplinary');
      Route::post('grievance-and-disciplinary/disciplinary/decision', 'GrievanceAndDisciplinery\DisciplinaryController@Decision')->name('GrievanceAndDisciplinery.Disciplinary.Decision'); // N4: confirm / approve / reject
      Route::get('grievance-and-disciplinary/disciplinery/investigation/{id}', 'GrievanceAndDisciplinery\DisciplinaryController@DisciplineryInvestigation')->name('GrievanceAndDisciplinery.Disciplinary.Investigation');
      Route::get('grievance-and-disciplinary/disciplinery/open-offence', 'GrievanceAndDisciplinery\DisciplinaryController@DisciplineryOpenOffence')->name('GrievanceAndDisciplinery.DisciplineryOpenOffence');
      Route::post('grievance-and-disciplinary/disciplinery/investigation-report/store', 'GrievanceAndDisciplinery\DisciplinaryController@InvestigationReportStore')->name('GrievanceAndDisciplinery.Disciplinary.InvestigationReportStore');
      Route::post('grievance-and-disciplinary/disciplinery/requestForStatement', 'GrievanceAndDisciplinery\DisciplinaryController@RequestForStatement')->name('GrievanceAndDisciplinery.Disciplinary.RequestForStatement');
      Route::get('grievance-and-disciplinary/disciplinery/{id}/download-report-pdf', 'GrievanceAndDisciplinery\DisciplinaryController@downloadDisciplinaryReportPdf')->name('GrievanceAndDisciplinery.Disciplinary.downloadReportPdf');


      Route::post('grievance-and-disciplinary/disciplinary/email-template', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryEmailTamplate')->name('GrievanceAndDisciplinery.Disciplinary.DisciplineryEmailTamplate');
      Route::get('grievance-and-disciplinary/disciplinary/email-template/index', 'GrievanceAndDisciplinery\ConfigurationController@DisciplineryEmailTamplateIndex')->name('GrievanceAndDisciplinery.Disciplinery.EmailTamplateIndex');
      Route::post('grievance-and-disciplinary/disciplinary/email-template/get', 'GrievanceAndDisciplinery\ConfigurationController@GetEmailTamplate')->name('GrievanceAndDisciplinery.Disciplinary.GetEmailTamplate');
      Route::get('grievance-and-disciplinary/disciplinary/history-and-logs', 'GrievanceAndDisciplinery\GrivanceController@HistoryAndLogs')->name('GrievanceAndDisciplinery.Disciplinary.HistoryAndLogs');



    //Laerning Module
    Route::get('learning/configuration', 'Learning\ConfigurationController@index')->name('learning.configration');
    Route::post('learning/categories/store', 'Learning\ConfigurationController@saveCategories')->name('learning.categories.save');
    Route::get('learning/categories/list', 'Learning\ConfigurationController@listCategories')->name('learning.categories.list');
    Route::put('learning/category/inline-update/{id?}', 'Learning\ConfigurationController@inlineCategoryUpdate')->name('learning.category.inlineUpdatecategory');
    Route::delete('learning/category/destroy/{id?}', 'Learning\ConfigurationController@destroyCategory')->name('learning.category.destroy');

    Route::post('learning/program/store', 'Learning\LearningProgramController@save')->name('learning.programs.save');
    Route::get('learning/program/index', 'Learning\LearningProgramController@index')->name('learning.programs.index');
    Route::get('learning/program/list', 'Learning\LearningProgramController@list')->name('learning.programs.list');
    Route::get('learning/program/view/{id}', 'Learning\LearningProgramController@show')->name('learning.programs.show');
    Route::get('learning/program/material/{id}', 'Learning\LearningProgramController@downloadMaterial')->name('learning.programs.material');
    Route::get('learning/program/trainer-image/{id}', 'Learning\LearningProgramController@trainerImage')->name('learning.programs.trainerImage');

    Route::get('learning/program/calendar', 'Learning\LearningCalendarController@index')->name('learning.calendar.index');
    Route::post('learning/program/calendar/add-session', 'Learning\LearningCalendarController@store')->name('learning.calendar.save');
    Route::get('/learning/program/details',  'Learning\LearningProgramController@getProgramDetails')->name('learning.program.details');
    Route::get('learning/get-sessions', 'Learning\LearningCalendarController@getSessions')->name('get.learning.sessions');
    Route::get('learning/my-compulsory-events', 'Learning\LearningCalendarController@myCompulsoryEvents')->name('learning.my.compulsory.events');

    Route::post('learning/mandatory-program/save', 'Learning\ConfigurationController@save_mandatory_program')->name('mandatory.learning.save');
    Route::get('/get-mandatory-positions', 'Learning\ConfigurationController@getMandatoryPositions')->name('get.mandatory.positions');

    Route::get('learning/mandatory-program/get', 'Learning\ConfigurationController@get_mandatory_program')->name('mandatory.learning.get');
    Route::get('learning/mandatory-program/list', 'Learning\ConfigurationController@list_mandatory_program')->name('learning.mandatory-programs.list');

    Route::get('learning/probationary-program/get', 'Learning\ConfigurationController@get_probationary_program')->name('probationary.learning.get');
    Route::get('learning/probationary-program/list', 'Learning\ConfigurationController@list_probationary_program')->name('learning.probationary-programs.list');
    Route::post('learning/probationary-program/save', 'Learning\ConfigurationController@save_probationary_program')->name('probationary.learning.save');

    Route::get('learning/request/add', 'Learning\LearningController@index')->name('learning.request.add');
    Route::post('learning/request/store', 'Learning\LearningController@store')->name('learning.request.store');
    Route::get('learning/request', 'Learning\LearningController@request')->name('learning.request.index');
    Route::get('learning/request/list', 'Learning\LearningController@list')->name('learning.request.list');
    Route::get('learning/request/details/{id}', 'Learning\DashboardController@details')->name('learning.request.details');

    Route::post('/learning/request/update-status', 'Learning\LearningController@updateStatus')->name('learning.request.updateStatus');

    Route::get('learning/schedule', 'Learning\TrainingScheduleController@schedule')->name('learning.schedule');
    Route::post('learning/schedule', 'Learning\TrainingScheduleController@store')->name('learning.schedule.store');
    Route::get('learning/schedule/index', 'Learning\TrainingScheduleController@index')->name('learning.schedule.index');
    Route::get('learning/schedule/list', 'Learning\TrainingScheduleController@list')->name('learning.schedule.list');

    Route::post('learning/employees/get-dept-wise','Learning\TrainingScheduleController@getEmployeesDeptwise')->name('get.employees.deptwise');
    Route::get('learning/program/{id}/detail','Learning\TrainingScheduleController@getProgramDetail')->name('learning.program.detail');
    Route::post('learning/schedule/inline-update','Learning\TrainingScheduleController@inlineUpdate')->name('learning.schedule.update');
    Route::post('learning/schedule/assign-feedback-form','Learning\TrainingScheduleController@feedbackformAssignParticipant')->name('learning.schedule.assignFeedbackForm');
    Route::post('learning/schedule/assign-evaluation-form','Learning\TrainingScheduleController@evaluationformAssignParticipant')->name('learning.schedule.assignEvaluationForm');
    Route::get('learning/schedule/{id}/feedback-responses','Learning\TrainingScheduleController@feedbackResponses')->name('learning.schedule.feedbackResponses');
    Route::get('learning/schedule/{id}/evaluation-responses','Learning\TrainingScheduleController@evaluationResponses')->name('learning.schedule.evaluationResponses');
    Route::get('learning/forms/list','Learning\TrainingScheduleController@getAssignableForms')->name('learning.forms.list');

    Route::get('learning/schedule/attendance', 'Learning\AttendanceController@index')->name('learning.schedule.attendance');
    Route::get('learning/schedule/attendance/list', 'Learning\AttendanceController@list')->name('learning.schedule.attendance.list');

   Route::post('learning/schedule/attendance/mark', 'Learning\AttendanceController@markAttendanceBulk')->name('attendance.mark');
   Route::get('learning/schedule/attendance/history/{employee_id}', 'Learning\AttendanceController@attendanceHistoryPage')->name('attendance.history.page');
   Route::get('learning/schedule/attendance/history/data/{employee_id}', 'Learning\AttendanceController@getAttendanceHistoryData')->name('attendance.history.data');
   Route::post('learning/schedule/attendance/save', 'Learning\AttendanceController@saveAttendance')->name('attendance.save');


   Route::post('learning/attendance-parameters/store', 'Learning\ConfigurationController@saveAttendanceParameters')->name('learning.attendance-parameters.save');
    Route::get('learning/attendance/chart-data', 'Learning\AttendanceController@getAttendanceChartData')->name('learning.attendance.chart-data');
    Route::get('learning/attendance/participation-chart-data', 'Learning\AttendanceController@getTrainingParticipationData')->name('learning.participation.chart-data');
    Route::get('learning/get-all-absentees', 'Learning\DashboardController@getAbsentees')->name('learning.absentees.getall');
    Route::get('learning/get-all-absentees-data', 'Learning\DashboardController@getAllAbsenteesData')->name('learning.absentees.getdata');

    Route::get('learning/training-history', 'Learning\TrainingScheduleController@history')->name('training.history');
    Route::get('learning/training-history/{id}/detail', 'Learning\TrainingScheduleController@historyDetail')->name('training.history.detail');


    //Feedback form builder
    Route::get('/feedback-form/create', 'Learning\FeedbackFormController@create')->name('feedback-form.create');
    Route::post('/feedback-form/store', 'Learning\FeedbackFormController@store')->name('feedback-form.store');
    Route::get('/feedback-form', 'Learning\FeedbackFormController@index')->name('feedback-form.index');
    Route::get('/feedback-form/list', 'Learning\FeedbackFormController@list')->name('feedback-form.list');
    Route::get('/feedback-form/edit/{id}', 'Learning\FeedbackFormController@edit')->name('feedback-form.edit');
    Route::get('/feedback-form/preview/{id}', 'Learning\FeedbackFormController@preview')->name('feedback-form.preview');
    Route::post('/feedback-form/update/{id}', 'Learning\FeedbackFormController@update')->name('feedback-form.update');
    Route::delete('/feedback-form/delete/{id}', 'Learning\FeedbackFormController@delete')->name('feedback-form.delete');

    // L&D L3: feedback-form.show / feedback-form.saveResponse removed (interview-module copies that crashed).
    Route::get('/feedback-form/view/{formId}/{responseId}', 'Learning\FeedbackFormController@viewResponse')->name('feedback-form.viewResponse');

    Route::get('/evaluation-form/create', 'Learning\EvaluationFormController@create')->name('evaluation-form.create');
    Route::post('/evaluation-form/store', 'Learning\EvaluationFormController@store')->name('evaluation-form.store');
    Route::get('/evaluation-form', 'Learning\EvaluationFormController@index')->name('evaluation-form.index');
    Route::get('/evaluation-form/list', 'Learning\EvaluationFormController@list')->name('evaluation-form.list');
    Route::get('/evaluation-form/edit/{id}', 'Learning\EvaluationFormController@edit')->name('evaluation-form.edit');
    Route::get('/evaluation-form/preview/{id}', 'Learning\EvaluationFormController@preview')->name('evaluation-form.preview');
    Route::post('/evaluation-form/update/{id}', 'Learning\EvaluationFormController@update')->name('evaluation-form.update');
    Route::delete('/evaluation-form/delete/{id}', 'Learning\EvaluationFormController@delete')->name('evaluation-form.delete');

    //  Survey Module
    Route::get('survey/schedule', 'Survey\SurveyController@index')->name('Survey.index');
    Route::get('survey/create', 'Survey\SurveyController@index')->name('Survey.create');
    Route::get('survey/get-all-employees', 'Survey\SurveyController@getSurveyAllEmployees')->name('Survey.getAllEmployees');
    Route::post('/survey/store', 'Survey\SurveyController@SaveSurvey')->name('Survey.store');
    Route::get('/survey/edit/{id}', 'Survey\SurveyController@SurveyEdit')->name('Survey.edit');
    Route::post('/survey/update/{id}', 'Survey\SurveyController@UpdateSurvey')->name('Survey.update');
    Route::get('/survey/view/{id}', 'Survey\SurveyController@SurveyView')->name('Survey.view');
    Route::get('survey/list', 'Survey\SurveyController@Surveylist')->name('Survey.Surveylist');
    Route::delete('survey/destroy/{id}', 'Survey\SurveyController@SurveyDestory')->name('Survey.Destory');
    Route::post('/survey/change-status', 'Survey\SurveyController@changeStatus')->name('Survey.changeStatus');
    Route::get('/survey/total-applicant/{id}', 'Survey\SurveyController@TotalApplicant')->name('Survey.TotalApplicant');

    Route::get('survey/complete-survey', 'Survey\SurveyController@CompleteSurvey')->name('Survey.CompleteSurvey');
    Route::get('survey/darft-survey', 'Survey\SurveyController@DarftSurvey')->name('Survey.DarftSurvey');

    Route::post('survey/notify-to-participants', 'Survey\SurveyController@NotifyToParticipants')->name('Survey.notifyToParticipants');
    Route::get('survey/get/pending-participants', 'Survey\SurveyController@GetPendingParticipants')->name('Survey.getPendingParticipants');

    Route::get('survey/get/near-to-deadline-survey', 'Survey\SurveyController@Getneartodeadlinesurvey')->name('Survey.Getneartodeadlinesurvey');
    Route::get('/survey/get/survey-results/{id}', 'Survey\SurveyController@GetSurveyResults')->name('Survey.GetSurveyResults');
    Route::get('survey/result-export', 'Survey\SurveyController@SurveyReultExport')->name('Survey.SurveyReultExport');
    Route::get('survey/download-question-ans/{id}', 'Survey\SurveyController@DownloadQuestionAndAns')->name('Survey.DownloadQuestionAndAns');

      //Support Module
      Route::get('support/index', 'Support\SupportController@index')->name('support.index');
      Route::get('support/get-data', 'Support\SupportController@getSupportData')->name('support.get.data');
      Route::post('support/store', 'Support\SupportController@store')->middleware('throttle:10,1')->name('support.store'); // Support L5: at most 10 new tickets a minute per user

      Route::get('support/chat/{support_id}', 'Support\SupportChatController@index')->name('support.chat.system');
      Route::post('support/chat/send-message', 'Support\SupportChatController@sendMessage')->name('support.chat.sendMessage');
      Route::get('support/chat/messages/{support_id}', 'Support\SupportChatController@fetchMessages')->name('support.chat.fetchMessage');

      Route::get('/support/view/{support_id}', 'Support\SupportController@view')->name('resort.supports.view');
      Route::get('support/{ticket}/file/{key}', 'Support\SupportController@file')->whereNumber('ticket')->name('resort.supports.file');
      Route::get('support/support-email-replyPage/{support_id}', 'Support\SupportController@replyEMail')->name('resort.email.replypage');

      Route::post('support/support-email-reply', 'Support\SupportController@sendReply')->name('resort.support-email.reply');


      //   File management
      Route::post('file-manage/create-folder', 'FileManagment\FileManageController@CreateFolder')->name('FileManage.CreateFolder');
      Route::get('file-manage/uncategorized-documents', 'FileManagment\FileManageController@UnCategoriesDocuments')->name('Categories.Documents');
      Route::get('file-manage/employees-folder',  'FileManagment\FileManageController@EmployeesFolderMangement')->name('Employees.Documents');
      Route::get('file-manage/get-folder', 'FileManagment\FileManageController@GetFolder')->name('FileManage.GetFolder');
      Route::post('file-manage/store-folder-files', 'FileManagment\FileManageController@StoreFolderFiles')->name('FileManage.StoreFolderFiles');
      Route::post( 'file-manage/folder-list', 'FileManagment\FileManageController@FolderList')->name('FileManage.FolderList');

      Route::post('file-manage/get/folder-files', 'FileManagment\FileManageController@GetFolderFiles')->name('FileManage.GetFolderFiles');
      Route::post('file-manage/rename-file', 'FileManagment\FileManageController@RenameFile')->name('FileManage.RenameFile');
      Route::post('file-manage/delete-file', 'FileManagment\FileManageController@DeleteFile')->name('FileManage.DeleteFile');
      Route::post('file-manage/share-file',  'FileManagment\FileManageController@ShareFile')->name('FileManage.ShareFile');
      // Wave C: sort a bulk upload (queued classification per file, user confirms before filing)
      Route::post('file-manage/ai-sort/upload', 'AppliedAiController@sortUpload')->name('FileManage.aiSort.upload')->middleware('throttle:10,1');
      Route::get('file-manage/ai-sort/status', 'AppliedAiController@sortStatus')->name('FileManage.aiSort.status');
      Route::post('file-manage/ai-sort/file', 'AppliedAiController@sortFile')->name('FileManage.aiSort.file');
      Route::post('file-manage/ai-sort/discard', 'AppliedAiController@sortDiscard')->name('FileManage.aiSort.discard');

      // File / Folder share feature (phase 1: internal only)
      Route::post(  'file-manage/shares',                'FileManagment\FileShareController@store')->name('FileShare.store');
      Route::delete('file-manage/shares/{id}',           'FileManagment\FileShareController@destroy')->name('FileShare.destroy');
      Route::get(   'file-manage/shares',                'FileManagment\FileShareController@index')->name('FileShare.index');
      Route::get(   'file-manage/shares/received',       'FileManagment\FileShareController@received')->name('FileShare.received');
      Route::get(   'file-manage/shares/employees',      'FileManagment\FileShareController@employeesSearch')->name('FileShare.employees');
      Route::get(   'file-manage/shares/departments',    'FileManagment\FileShareController@departments')->name('FileShare.departments');
      Route::post('file-manage/show-the-folder-wise-data', 'FileManagment\FileManageController@ShowthefolderWiseData')->name('FileManage.ShowthefolderWiseData');
      Route::get('file-manage/permission', 'FileManagment\FilePermissionController@index')->name('FileManage.Permission');
      Route::post('file-manage/get/permission-file', 'FileManagment\FilePermissionController@GetPermissionfile')->name('FileManage.GetPermissionfile');
      Route::post('file-manage/file-permission/store', 'FileManagment\FilePermissionController@StoreFilePermission')->name('FileManage.StoreFilePermission');
      Route::post('file-manage/file-permission/search', 'FileManagment\FilePermissionController@SearchPermissionfile')->name('FileManage.SearchPermissionfile');
      Route::post('file-manage/employee-folder/create', 'FileManagment\FileManageController@CreateEmployeeFolder')->name('FileManage.CreateEmployeeFolder');
      Route::post('file-manage/move-folder', 'FileManagment\FileManageController@MoveFolder')->name('FileManage.MoveFolder');
      Route::post('file-manage/advance-search', 'FileManagment\FileManageController@AdvanceSearch')->name('FileManage.AdvanceSearch');
      Route::get('file-manage/get-uncategorized-doc', 'FileManagment\DashboardController@GetUncategorizedDoc')->name('FileManage.GetUncategorizedDoc');

      Route::get('file-manage/audit-logs/dashboard-list', 'FileManagment\DashboardController@AuditLogsDashboardList')->name('FileManage.AuditLogsDashboardList');
      Route::get('file-manage/audit-logs/list', 'FileManagment\FileManageController@AuditLogsList')->name('FileManage.AuditLogsList');

      // Wave B: server-served, access-checked and logged download.
      Route::get('file-manage/download/{uniqueId}', 'FileManagment\FileDownloadController@download')->name('FileManage.download');




      Route::get('file-manage/file-version-dashboard-list', 'FileManagment\DashboardController@FileVersionDashboardList')->name('FileManage.FileVersionDashboardList');
      Route::get('file-manage/file-version-list', 'FileManagment\FileManageController@FileVersionList')->name('FileManage.FileVersionList');
      Route::get('file-manage/file-version/{id}/open', 'FileManagment\FileManageController@OpenFileVersion')->name('FileManage.FileVersionOpen');
      Route::post('file-manage/file-version/{id}/restore', 'FileManagment\FileManageController@RestoreFileVersion')->name('FileManage.FileVersionRestore');



      // Visa (V-02: whole module gated HR/Finance/GM-read via visa.access;
      // every mutating route additionally gated HR/Finance-only via
      // visa.write — was completely open to every portal login before.)
      Route::middleware(['visa.access'])->group(function () {

      Route::get('visa/configuration', 'Visa\ConfigurationController@index')->name('visa.config');
      Route::post('visa/nationality', 'Visa\ConfigurationController@NationalityStore')->name('resort.visa.nationality.store')->middleware('visa.write');
      Route::get('visa/nationality/index', 'Visa\ConfigurationController@NationalityIndex')->name('resort.visa.NationalityIndex');
      Route::put('/visa/nationality/update/{id?}', 'Visa\ConfigurationController@NationalityUpdate')->name('resort.visa.nationality.update')->middleware('visa.write');
      Route::delete('visa/nationality/destroy/{id}', 'Visa\ConfigurationController@Destroy')->name('resort.visa.nationality.destroy')->middleware('visa.write');
      Route::get('visa/nationality/export', 'Visa\ConfigurationController@Nationalityexport')->name('visa.natioanlity.export');
      Route::post('visa/nationality/import', 'Visa\ConfigurationController@NationalityImport')->name('resort.visa.nationality.Import')->middleware('visa.write');
      Route::post('visa/amt-form', 'Visa\ConfigurationController@VisaAmtForm')->name('resort.visa.VisaAmtForm')->middleware('visa.write');
      Route::post('visa/deposit-refund', 'Visa\ConfigurationController@DepositRefundStore')->name('resort.visa.DepositRefundStore')->middleware('visa.write');
      Route::post('visa/reminder-alert', 'Visa\ConfigurationController@Reminderalert')->name('resort.visa.Reminderalert')->middleware('visa.write');
      Route::get('visa/document-type/index', 'Visa\ConfigurationController@DocumentTypeIndex')->name('resort.visa.DocumentTypeIndex');
      Route::post('visa/document-type', 'Visa\ConfigurationController@DocumentType')->name('resort.visa.DocumentType')->middleware('visa.write');
      Route::put('/visa/document-type/{id?}', 'Visa\ConfigurationController@DocumentTypeUpdate')->name('resort.visa.DocumentType.update')->middleware('visa.write');
      Route::delete('visa/document-type/delete/{id}', 'Visa\ConfigurationController@DocumentTypeDelete')->name('resort.visa.DocumentTypeDelete')->middleware('visa.write');

      Route::post('visa/wallet/store', 'Visa\ConfigurationController@VisaWalletsStore')->name('resort.visa.VisaWalletsStore')->middleware('visa.write');
      Route::get('visa/wallet/index', 'Visa\ConfigurationController@WalletIndex')->name('resort.visa.WalletIndex');
      Route::put('/visa/wallet/update/{id?}', 'Visa\ConfigurationController@UpdateWallet')->name('resort.visa.UpdateWallet')->middleware('visa.write');
      Route::delete('visa/wallet/destroy/{id}', 'Visa\ConfigurationController@WalletDestroy')->name('resort.visa.WalletDestroy')->middleware('visa.write');


      // Route::post('visa/document-segmentation', 'Visa\ConfigurationController@DocumentSegmentationStore')->name('resort.visa.DocumentSegmentationStore');

      Route::get('visa/document-management', 'Visa\DocumentController@index')->name('resort.visa.DocumentManage');

      // Manual (no-AI) document-extraction endpoints — replace the AI_URL calls
      // so the create-employee wizard advances past step 2 even when the AI
      // service is down. See DocumentController for details.
      Route::post('visa/manual/passport-expiry', 'Visa\DocumentController@PassportExpiryManual')->name('resort.visa.PassportExpiryManual')->middleware('visa.write');
      Route::post('visa/manual/check-cv', 'Visa\DocumentController@CheckCvManual')->name('resort.visa.CheckCvManual')->middleware('visa.write');
      Route::post('visa/manual/education', 'Visa\DocumentController@EducationManual')->name('resort.visa.EducationManual')->middleware('visa.write');
      Route::post('visa/manual/experience', 'Visa\DocumentController@ExperienceManual')->name('resort.visa.ExperienceManual')->middleware('visa.write');

      Route::post('visa/xpact-edit-amt', 'Visa\DashboardController@VisaXpactUpdateAmt')->name('resort.visa.VisaXpactEditAmt')->middleware('visa.write');


      //  Visa Renewal
      Route::get('visa/renewal', 'Visa\RenewalController@index')->name('resort.visa.RenewalView');
      Route::post('visa/getemployee/details', 'Visa\RenewalController@GetEmployeeDetails')->name('resorts.visa.renewal.getEmployeeDetails')->middleware('visa.write');
      Route::post('visa/upload-separate-file-using-ai', 'Visa\RenewalController@UploadSeparetFileUsingAi')->name('resorts.visa.renewal.UploadSeparetFileUsingAi')->middleware('visa.write');
      Route::post('visa/upload-quota-slot', 'Visa\RenewalController@UploadQuotaSlot')->name('resorts.visa.renewal.UploadQuotaSlot')->middleware('visa.write');
      Route::get('visa/overview-dashboard-expiry', 'Visa\RenewalController@OrverviewDashbordExpiry')->name('resort.visa.OrverviewDashbordExpiry');




      // Expat Employee
      Route::get('visa/xpact-employee', 'Visa\XpactEmployeeController@XpactEmpIndex')->name('resort.visa.xpactEmployee');
      Route::get('visa/xpact-employee/details/{id}', 'Visa\XpactEmployeeController@XpactEmpDetails')->name('resort.visa.XpactEmpDetails');
      Route::post('visa/xpact-employee/details/update', 'Visa\XpactEmployeeController@UpdateXpatDetails')->name('resort.visa.UpdateXpatDetails')->middleware('visa.write');
      Route::get('visa/quota-slot/pending-fee', 'Visa\XpactEmployeeController@XpactEmpBudgetCost')->name('resort.visa.Quota_Slot_PendingFee');
      Route::post('visa/quota-slot/makr-as-paid', 'Visa\XpactEmployeeController@QuotaSlotMakrasPaid')->name('resort.visa.Quota_Slot_MakrasPaid')->middleware('visa.write');
      Route::get('visa/past-transection-history', 'Visa\XpactEmployeeController@PastTransectionHistory')->name('resort.visa.PastTransectionHistory');
      Route::post('visa/employee-wise-file-upload', 'Visa\XpactEmployeeController@EmployeeWiseVisaDocumentUpload')->name('resort.visa.EmployeeWiseVisaDocumentUpload')->middleware('visa.write');
      Route::get('visa/xpact-employee-file-download/{id?}', 'Visa\XpactEmployeeController@XpactEmpFileDownload')->name('resort.visa.XpactEmpFileDownload');
    // VerifyDetails

     Route::get('visa/verify-details','Visa\RenewalController@VerifyDetails')->name('resort.visa.VerifyDetails');
     Route::post('visa/verify-details/update','Visa\RenewalController@UpdateExpiryRecord')->name('resort.visa.UpdateExpiryRecord')->middleware('visa.write');
     Route::post('visa/verify-details/submit','Visa\RenewalController@SubmitVerifiedDetails')->name('resort.visa.SubmitVerifiedDetails')->middleware('visa.write');


      // Visa Dashboard Routes

      Route::post('visa/wallet-to-wallet-transfer', 'Visa\FundTransferController@VisaWalletToWalletTransfer')->name('resort.visa.VisaWalletToWalletTransfer')->middleware('visa.write');
      Route::get('visa/transection-history', 'Visa\FundTransferController@TransectionHistory')->name('resort.visa.TransectionHistory');
      Route::get('visa/transaction-history/list', 'Visa\FundTransferController@TransectionHistoryIndex')->name('resort.visa.TransectionHistoryIndex');
      Route::get('visa/nationality-wise-employee-deposit-and-count', 'Visa\DashboardController@NatioanlityWiseEmployeeDepositAndCount')->name('resort.visa.NatioanlityWiseEmployeeDepositAndCount');

      Route::get('visa/nationality-wise-employee-list', 'Visa\DashboardController@NatioanlityWiseEmployeeList')->name('resort.visa.NatioanlityWiseEmployeeList');

       Route::get('visa/nationality-wise-employee-deposit-and-count-details', 'Visa\DashboardController@NatioanlityWiseEmployeeDepositAndCountDetails')->name('resort.visa.NatioanlityWiseEmployeeDepositAndCountDetails');


      Route::get('visa/dashboard/liability-breakdown', 'Visa\DashboardController@LiabilityBreakDown')->name('resort.visa.LiabilityBreakDown');
      Route::get('visa/nationality-wise-employee-breakdown-chart', 'Visa\DashboardController@NatioanlityWiseEmployeeBreakDownChart')->name('resort.visa.NatioanlityWiseEmployeeBreakDownChart');
      Route::get('visa/dashboard-flag-wise-get-data', 'Visa\DashboardController@DasbhoardFlagWiseGetData')->name('resort.visa.DasbhoardFlagWiseGetData');

      //  Xpact Sync
      Route::get('visa/xpact-sync', 'Visa\FetchDataAiController@index')->name('resort.visa.XpactSync');
      Route::post('visa/store', 'Visa\FetchDataAiController@store')->name('resorts.visa.xpactsync.store')->middleware(['visa.write', 'throttle:10,1']);
      Route::get('visa/xpact-sync/status/{id}', 'Visa\FetchDataAiController@syncStatus')->name('resorts.visa.xpactsync.status');
      Route::post('visa/xpact-sync/bulk', 'Visa\FetchDataAiController@bulkStore')->name('resorts.visa.xpactsync.bulk')->middleware(['visa.write', 'throttle:5,1']);
      // W3 review (read-only, behind visa.wallet_ledger_enabled) + one-place visa fee configuration
      Route::get('visa/wallet-ledger', 'Visa\WalletLedgerController@ledger')->name('resort.visa.WalletLedger');
      Route::post('visa/wallet-ledger/confirm-deposit', 'Visa\WalletLedgerController@confirmDeposit')->name('resort.visa.WalletLedger.confirmDeposit')->middleware('visa.write'); // CR 3
      Route::get('visa/fee-config', 'Visa\WalletLedgerController@feeConfig')->name('resort.visa.FeeConfig');
      Route::post('visa/fee-config', 'Visa\WalletLedgerController@feeConfigStore')->name('resort.visa.FeeConfig.store')->middleware('visa.write');
      // Wave C applied AI (AppliedAiController): plain-English Xpat filter, receipt reading -> HR-confirmed Mark as Paid
      Route::post('visa/ai/xpat-filter', 'AppliedAiController@xpatFilter')->name('resort.visa.ai.xpatFilter')->middleware('throttle:20,1');
      Route::post('visa/ai/read-receipt', 'AppliedAiController@readReceipt')->name('resort.visa.ai.readReceipt')->middleware(['visa.write', 'throttle:10,1']);
      Route::post('visa/ai/receipt-confirm', 'AppliedAiController@receiptConfirm')->name('resort.visa.ai.receiptConfirm')->middleware('visa.write');

      //  Visa Expiry page

      Route::get('visa/expiry','Visa\ExpiryController@index')->name('resort.visa.Expiry');

      //Steps
      Route::post('visa/passport-expiry','Visa\RenewalController@PassportExpiry')->name('visa.passport.Checkexpiry')->middleware('visa.write');
      Route::post('visa/check-cv','Visa\RenewalController@CheckCv')->name('resort.visa.CheckCv')->middleware('visa.write');
      Route::post('visa/education','Visa\RenewalController@Education')->name('resort.visa.Education')->middleware('visa.write');
      Route::post('visa/experience','Visa\RenewalController@Experience')->name('resort.visa.Experience')->middleware('visa.write');
      Route::post('visa/create-employee','Visa\DocumentController@CreateEmployee')->name('resort.visa.CreateEmployee')->middleware('visa.write');



      // Payment Request
      Route::get('visa/payment-request','Visa\PaymentRequestController@Create')->name('resort.visa.PaymentRequest');
      Route::post('visa/payment-request/submit', 'Visa\PaymentRequestController@PaymentRequestSubmit')->name('resort.visa.PaymentRequestSubmit')->middleware('visa.write');
      Route::get('visa/bulk-renewal', 'Visa\PaymentRequestController@BulkRenewal')->name('resort.visa.BulkRenewal');
      Route::post('visa/bulk-renewal/pay', 'Visa\PaymentRequestController@BulkRenewalPay')->name('resort.visa.BulkRenewalPay')->middleware('visa.write');
      Route::get('visa/payment-request/index','Visa\PaymentRequestController@index')->name('resort.visa.PaymentRequestIndex');
      Route::get('visa/payment-request/details/{id}','Visa\PaymentRequestController@PaymentRequestDetails')->name('resort.visa.PaymentRequestDetails');

      Route::post('visa/payment-request/rejected', 'Visa\PaymentRequestController@PaymentRequestRejected')->name('resort.visa.PaymentRequestRejected')->middleware('visa.write');
      Route::get('visa/payment-request/download/{id}','Visa\PaymentRequestController@DownloadPymentRequest')->name('resort.visa.DownloadPymentRequest');
      Route::get('visa/payment-request/throw-renewal/{id}/{childid}','Visa\PaymentRequestController@PaymentRequestThrowRenewal')->name('resort.visa.PaymentRequestThrowRenewal');


    // PaymentDepositRequestController
      Route::get('visa/deposit-request','Visa\PaymentDepositRequestController@index')->name('resort.visa.DepositRequest');
      Route::post('visa/deposit-request/refund', 'Visa\PaymentDepositRequestController@DepositeRefundStore')->name('visa.deposit.refund.store')->middleware('visa.write');
      Route::post('visa/deposit-request/search','Visa\PaymentDepositRequestController@DepositRequestSearch')->name('visa.deposit.refund.search');
      Route::get('visa/deposit-request/dashboard','Visa\PaymentDepositRequestController@DashboardDepositRequest')->name('visa.deposit.DashboardDepositRequest');

      // Liabilities
      Route::get('visa/liabilities','Visa\LiabilitiesController@Index')->name('resort.visa.Liabilities');
      Route::get('visa/fetch-total-employees','Visa\LiabilitiesController@FetchTotalEmployees')->name('resort.visa.FetchTotalEmployees');
      Route::get('visa/liability-breakdown','Visa\LiabilitiesController@LiabilityBreakdown')->name('resort.visa.LiabilityBreakdown');

      }); // end visa.access group

    //Incident Module

    Route::get('incident/configuration', 'Incident\ConfigurationController@index')->name('incident.configration');
    Route::get('incident/categories/view', 'Incident\ConfigurationController@viewCategories')->name('incident.categories.view');
    Route::get('incident/categories/list', 'Incident\ConfigurationController@categoriesList')->name('incident.categories.list');
    Route::post('incident/categories/store', 'Incident\ConfigurationController@storeCategories')->name('incident.categories.store');
    Route::put('incident/categories/inline-upadte/{id?}', 'Incident\ConfigurationController@CategoryinlineUpdate')->name('incident.categories.inlineUpdate');
    Route::delete('incident/categories/destroy/{id}', 'Incident\ConfigurationController@categoryDestory')->name('incident.categories.destory');

    Route::get('incident/sub-categories/view', 'Incident\ConfigurationController@viewSubCategories')->name('incident.subcategories.view');
    Route::get('incident/sub-categories/list', 'Incident\ConfigurationController@subcategoriesList')->name('incident.subcategories.list');
    Route::post('incident/sub-categories/store', 'Incident\ConfigurationController@storeSubCategories')->name('incident.subcategories.store');
    Route::put('incident/sub-categories/inline-upadte/{id?}', 'Incident\ConfigurationController@subcategoryinlineUpdate')->name('incident.subcategories.inlineUpdate');
    Route::delete('incident/sub-categories/destroy/{id}', 'Incident\ConfigurationController@subcategoryDestory')->name('incident.subcategories.destory');

    Route::get('incident/committees/view', 'Incident\ConfigurationController@viewCommittees')->name('incident.committees.view');
    Route::get('incident/committees/list', 'Incident\ConfigurationController@committeeList')->name('incident.committees.list');
    Route::post('incident/committees/store', 'Incident\ConfigurationController@storeCommittees')->name('incident.committees.store');
    Route::put('incident/committees/inline-upadte/{id?}', 'Incident\ConfigurationController@committeeinlineUpdate')->name('incident.committees.inlineUpdate');
    Route::delete('incident/committees/destroy/{id}', 'Incident\ConfigurationController@committeeDestory')->name('incident.committees.destory');

   Route::post('incident/resolution-timeline/store', 'Incident\ConfigurationController@storeResolutionTimeline')->name('incident.resolution-timeline.store');
   Route::post('incident/meeting-reminder/store', 'Incident\ConfigurationController@storeMeetingReminder')->name('incident.meeting-reminder.store');
   Route::post('incident/severity-levels/store', 'Incident\ConfigurationController@saveSeverityLevels')->name('incident.severity.store');
   Route::post('incident/status/store', 'Incident\ConfigurationController@saveStatus')->name('incident.status.store');

  Route::get('incident/followup-actions/view', 'Incident\ConfigurationController@viewFolloupActions')->name('incident.followup-actions.view');
  Route::get('incident/followup-actions/list', 'Incident\ConfigurationController@FolloupActionsList')->name('incident.followup-actions.list');
  Route::post('incident/followup-actions/store', 'Incident\ConfigurationController@storeFolloupActions')->name('incident.followup-actions.store');
  Route::put('incident/followup-actions/inline-upadte/{id?}', 'Incident\ConfigurationController@folloupActionsinlineUpdate')->name('incident.followup-actions.inlineUpdate');
  Route::delete('incident/followup-actions/destroy/{id}', 'Incident\ConfigurationController@folloupActionsDestory')->name('incident.followup-actions.destory');

  Route::get('incident/outcome-type/view', 'Incident\ConfigurationController@viewOutcomeType')->name('incident.outcome-type.view');
  Route::get('incident/outcome-type/list', 'Incident\ConfigurationController@outcomeTypeList')->name('incident.outcome-type.list');
  Route::post('incident/outcome-type/store', 'Incident\ConfigurationController@storeOutcomeType')->name('incident.outcome-type.store');
  Route::put('incident/outcome-type/inline-upadte/{id?}', 'Incident\ConfigurationController@outcomeTypeinlineUpdate')->name('incident.outcome-type.inlineUpdate');
  Route::delete('incident/outcome-type/destroy/{id}', 'Incident\ConfigurationController@outcomeTypeDestory')->name('incident.outcome-type.destory');

  Route::get('incident/action-taken/view', 'Incident\ConfigurationController@viewActionTaken')->name('incident.action-taken.view');
  Route::get('incident/action-taken/list', 'Incident\ConfigurationController@ActionTakenList')->name('incident.action-taken.list');
  Route::post('incident/action-taken/store', 'Incident\ConfigurationController@storeActionTaken')->name('incident.action-taken.store');
  Route::put('incident/action-taken/inline-upadte/{id?}', 'Incident\ConfigurationController@actionTakeninlineUpdate')->name('incident.action-taken.inlineUpdate');
  Route::delete('incident/action-taken/destroy/{id}', 'Incident\ConfigurationController@actionTakenDestory')->name('incident.action-taken.destory');


   Route::get('incidents/', 'Incident\IncidentController@index')->name('incident.index');
   Route::get('incidents/list', 'Incident\IncidentController@list')->name('incident.list');
   Route::get('incidents/resolved-list', 'Incident\IncidentController@resolvedList')->name('incident.resolved.list');

   Route::get('incidents/view-details/{id}', 'Incident\IncidentController@view')->name('incident.view');
   Route::get('incidents/investigation/{id}', 'Incident\IncidentController@investigation')->name('incident.investigation');

   Route::post('incidents/destroy', 'Incident\IncidentController@destroy')->name('incident.delete');
   Route::post('incidents/assign', 'Incident\IncidentController@assign')->name('incident.assign');
   Route::post('incidents/investigation/store', 'Incident\IncidentController@storeInvestigation')->name('incident.investigation.store');

   Route::get('incidents/meeting', 'Incident\IncidentMeetingController@index')->name('incident.meeting');
   Route::get('incidents/meeting/list', 'Incident\IncidentMeetingController@list')->name('incident.meeting.list');
   Route::get('incidents/meeting/create/{id}', 'Incident\IncidentMeetingController@create')->name('incident.meeting.create');
   Route::post('incidents/meeting/store', 'Incident\IncidentMeetingController@store')->name('incident.meeting.store');
   Route::get('incidents/meeting/view-details/{id}', 'Incident\IncidentMeetingController@details')->name('incident.meeting.detail');

   Route::post('incidents/meeting/inline-update','Incident\IncidentMeetingController@inlineUpdate')->name('incident.meeting.inlineUpdate');
   Route::delete('incidents/meeting/delete/{id}','Incident\IncidentMeetingController@delete')->name('incident.meeting.delete');

   Route::get('incidents/calendar', 'Incident\IncidentMeetingCalendarController@index')->name('incident.calendar');
   Route::get('incidents/calendar/get-incidents', 'Incident\IncidentMeetingCalendarController@getIncidentMeetings')->name('incident.calendar.get-meetings');

   Route::post('incidents/request-statement', 'Incident\IncidentController@requestEmployeeStatements')->name('incident.request-statement');
   Route::get('incidents/get/department-wise-participation', 'Incident\DashboardController@getDepartmentWiseParticipation')->name('incident.chart.getDepartmentWiseParticipation');
   Route::get('incidents/get-trends', 'Incident\DashboardController@getIncidentTrends')->name('incident.chart.getTrends');

   Route::get('incidents/hod/get-trends', 'Incident\DashboardController@gethodIncidentTrends')->name('incident.hod-chart.getTrends');

   Route::get('incidents/get-resolution-stats','Incident\DashboardController@getResolutionTimelineStats')->name('incident.getResolutionTimelineStats');
   Route::get('incidents/hod/get-resolution-stats','Incident\DashboardController@getResolutionTimelineData')->name('incident.hod.getResolutionTimelineStats');

   Route::get('incidents/get-upcoming-meetings', 'Incident\DashboardController@getUpcomingMeetings')->name('incident.getUpcomingMeetings');
   Route::get('incidents/preventive/list', 'Incident\DashboardController@getPreventiveActions')
   ->name('incident.preventive.list');
   Route::get('/incidents/preventive-measures', 'Incident\DashboardController@preventiveMeasuresList')->name('incident.preventive');
  Route::get('/incidents/pending-approvals', 'Incident\DashboardController@pendingApprovalsList')->name('incident.pending-approvals');

   Route::get('incidents/pending-resolutions', 'Incident\DashboardController@getPendingResolutionApprovals')->name('incident.pendingResolutions');
   Route::get('/incidents/incident-status-chart', 'Incident\DashboardController@getIncidentStatusStats')->name('incident.getIncident.chartdata');

   Route::get('incidents/todo-list', 'Incident\DashboardController@getIncidentTodoList')->name('incident.todoList');

   Route::get('incidents/hod-preventive/list', 'Incident\DashboardController@gethodPreventiveActions')
   ->name('incident.preventive.hodlist');
   Route::get('/incidents/hod-preventive-measures', 'Incident\DashboardController@hodpreventiveMeasuresList')->name('incident.hod.preventive');
   Route::get('/incidents/hod-pending-approvals', 'Incident\DashboardController@getPendingResolutionApprovalsforHOD')->name('incident.hod-pending-approvals');
   Route::post('/incidents/approve', 'Incident\IncidentController@approve')->name('incident.investigation.approve');
   Route::post('/incidents/approve-or-reject', 'Incident\IncidentController@approveOrReject')->name('incident.investigation.approvedorreject');
   Route::post('/incidents/resolve', 'Incident\IncidentController@resolve')->name('incident.resolve');
   Route::get('/incidents/{id}/download-report-pdf', 'Incident\IncidentController@downloadIncidentReportPdf')->name('incident.downloadReportPdf');

       //People module start
       Route::get('/division-department-data/{id?}', 'People\DashboardController@getDepartmentCounts')->name('get.division-by-dept');
       Route::get('/get-employee-stats', 'People\DashboardController@getEmployeeStats')->name('get.employeeStats');
        Route::get('employees/all-ids', 'People\Employee\EmployeeController@getAllEmployeeIds')->name('people.employees.all-ids');

       //Announcement
       Route::get('people/announcement/create', 'People\AnnouncementController@create')->name('people.announcement.create');
       Route::get('people/announcements', 'People\AnnouncementController@index')->name('people.announcements');
       Route::post('people/announcements/store', 'People\AnnouncementController@store')->name('people.announcements.store');
       Route::get('people/announcements/view/{id}', 'People\AnnouncementController@view')->name('people.announcements.view');
       Route::get('people/announcements/edit/{id}', 'People\AnnouncementController@edit')->name('people.announcements.edit');
       Route::post('people/announcements/update/{id}', 'People\AnnouncementController@update')->name('people.announcements.update');
       Route::get('people/announcements/employee-details', 'People\AnnouncementController@getEmployeeDetails')->name('people.announcements.employee-detail');

       Route::post('/people/announcements/archive',  'People\AnnouncementController@archive')->name('people.announcements.archive');
       Route::post('/people/announcements/restore', 'People\AnnouncementController@restore')->name('people.announcements.restore');

       //promotion start
        //Promotion Dasboard
        Route::get('/people/promotion/dashboard', 'People\Promotion\DashboardController@index')->name('people.promotion.dashboard');
       Route::get('/people/promotion/initiate-promotion', 'People\Promotion\PromotionController@index')->name('people.promotion.initiate');
       Route::get('/people/promotion/positions-for-employee', 'People\Promotion\PromotionController@getPositionsForPromotion')->name('people.promotion.positionsForEmployee');
       Route::get('people/job-description/by-position/{posId}', 'TalentAcquisition\JobDescriptionController@fetchByPosition')->name('job.description.by.position');
       Route::get('people/benefit-grid/view/{level}', 'BenifitGridController@viewByLevel')
       ->name('benefit.grid.view');

       // Benefit Grade Levels config screen (People\BenefitGradeLevelController)
       // — the controller and its blade view already existed but had no
       // routes registered anywhere, so the page was unreachable. Needed
       // now as the home for mapping Housekeeping Service Catalog
       // eligibility per grade level.
       Route::get('people/benefit-grade-level', 'People\BenefitGradeLevelController@index')->name('resort.benefitgradelevel.index');
       Route::get('people/benefit-grade-level/list', 'People\BenefitGradeLevelController@list')->name('resort.benefitgradelevel.list');
       Route::post('people/benefit-grade-level/store', 'People\BenefitGradeLevelController@store')->name('resort.benefitgradelevel.store');
       Route::put('people/benefit-grade-level/{id?}', 'People\BenefitGradeLevelController@inlineUpdate')->name('resort.benefitgradelevel.inlineUpdate');
       Route::delete('people/benefit-grade-level/{id}', 'People\BenefitGradeLevelController@destroy')->name('resort.benefitgradelevel.destroy');
       Route::get('people/benefit-grade-level/{id?}/ranks', 'People\BenefitGradeLevelController@ranksFor')->name('resort.benefitgradelevel.ranksFor');
       Route::post('people/benefit-grade-level/{id?}/ranks', 'People\BenefitGradeLevelController@updateRanks')->name('resort.benefitgradelevel.updateRanks');
       Route::get('people/benefit-grade-level/{id?}/housekeeping-services', 'People\BenefitGradeLevelController@housekeepingServicesFor')->name('resort.benefitgradelevel.housekeepingServicesFor');
       Route::post('people/benefit-grade-level/{id?}/housekeeping-services', 'People\BenefitGradeLevelController@updateHousekeepingServices')->name('resort.benefitgradelevel.updateHousekeepingServices');
       Route::post('people/housekeeping-service/store', 'People\BenefitGradeLevelController@storeHousekeepingService')->name('resort.housekeepingservice.store');
       Route::delete('people/housekeeping-service/{id}', 'People\BenefitGradeLevelController@destroyHousekeepingService')->name('resort.housekeepingservice.destroy');
       Route::post('people/promotion/submit', 'People\Promotion\PromotionController@submitPromotion')->name('promotion.submit');
       Route::get('/people/promotion/list', 'People\Promotion\PromotionController@list')->name('people.promotion.list');
       Route::get('/people/promotion/filter', 'People\Promotion\DashboardController@filter')->name('people.promotion.filter');
       Route::get('/people/promotion/get-poition-details', 'People\Promotion\PromotionController@getPosDetails')->name('position.get.details');
      Route::get('/people/promotion/approval/{id}', 'People\Promotion\PromotionController@approval')->name('promotion.approval');
      Route::get('/people/promotion/detail/{id}', 'People\Promotion\PromotionController@detail')->name('promotion.details');
      Route::post('people/promotion/{id}/{action}', 'People\Promotion\PromotionController@handlePromotionApproval')->name('promotion.review.action');
      Route::post('/people/promotion/send-letter', 'People\Promotion\PromotionController@sendPromotionLetter')->name('promotion.send-letter');
      Route::get('/people/promotion/{id}/download-letter', 'People\Promotion\PromotionController@downloadPromotionLetter')->name('promotion.download-letter');
      Route::post('/people/promotion/confirm-promotion','People\Promotion\PromotionController@confirmPromotion')->name('promotion.confirm');
      Route::get('/people/promotion/history', 'People\Promotion\PromotionController@getHistory')->name('people.promotion.history');
      Route::get('/promotion-history/export/excel', 'People\Promotion\PromotionController@exportExcel')->name('promotion.history.export.excel');
      Route::get('/promotion-history/export/pdf', 'People\Promotion\PromotionController@exportPDF')->name('promotion.history.export.pdf');
      Route::get('/promotion/basic-salary-data', 'People\Promotion\DashboardController@getBasicSalaryData')->name('promotion.basic-salary.data');
      Route::post('/people/promotion/inline-update', 'People\Promotion\PromotionController@inlineUpdate')->name('promotion.inlineUpdate');
      Route::post('/people/promotion/get-employee-wise-filter-data', 'People\Promotion\PromotionController@GetEmployeeWiseFilterData')->name('resort.promotion.getFilteredEmployees');

       //Promotion End

       //People Configuration
       Route::get('/people/configuration', 'People\ConfigController@index')->name('people.config');
       Route::post('/people/announcement-category', 'People\ConfigController@storeCategory')->name('announcement.category.store');
       Route::get('/people/announcement-category/index', 'People\ConfigController@announcementCategories')->name('announcement.categories');
       Route::put('people/announcement-category/inline-update/{id?}', 'People\ConfigController@CategoryinlineUpdate')->name('announcement.categories.inlineUpdate');
       Route::delete('people/announcement-category/destroy/{id}', 'People\ConfigController@categoryDestory')->name('announcement.category.destory');

       Route::post('/people/configuration/resignation-withdrawal', 'People\ConfigController@EmployeeResignationWithdrawalConfigStore')->name('people.config.resignation-withdrawal-config');

       // Letterhead & E-signature configuration (used by document/letter PDFs).
       Route::get('/people/configuration/letterhead', 'People\ConfigController@letterheadIndex')->name('people.config.letterhead');
       Route::post('/people/configuration/letterhead/store', 'People\ConfigController@letterheadStore')->name('people.config.letterhead.store');

      // §35 — Casuals payment model + per-position basic salary/commission.
      Route::get('/people/configuration/casual-payment-model', 'People\configuration\CasualPaymentModelController@index')->name('people.casualPaymentModel.index');
      Route::post('/people/configuration/casual-payment-model', 'People\configuration\CasualPaymentModelController@storeModel')->name('people.casualPaymentModel.storeModel');
      Route::post('/people/configuration/casual-payment-model/position-pay', 'People\configuration\CasualPaymentModelController@storePositionPay')->name('people.casualPaymentModel.storePositionPay');
      Route::post('/people/configuration/casual-payment-model/employee-pay', 'People\configuration\CasualPaymentModelController@storeEmployeePay')->name('people.casualPaymentModel.storeEmployeePay');
      Route::delete('/people/configuration/casual-payment-model/employee-pay', 'People\configuration\CasualPaymentModelController@destroyEmployeePay')->name('people.casualPaymentModel.destroyEmployeePay');

      //  Exit Clearance Module configuration
      Route::get('/people/exit-clearance-forms', 'People\configuration\ExitClearanceController@index')->name('people.exit-clearance.index');
      Route::get('/people/exit-clearance/list', 'People\configuration\ExitClearanceController@list')->name('people.exit-clearance.list');
      Route::get('/people/exit-clearance/create', 'People\configuration\ExitClearanceController@create')->name('people.exit-clearance.create');
      Route::post('/people/exit-clearance/store', 'People\configuration\ExitClearanceController@store')->name('people.exit-clearance.store');
      Route::get('/people/exit-clearance/edit/{id}', 'People\configuration\ExitClearanceController@edit')->name('people.exit-clearance.edit');
      Route::post('/people/exit-clearance/update/{id}', 'People\configuration\ExitClearanceController@update')->name('people.exit-clearance.update');
      Route::delete('/people/exit-clearance/destroy/{id}', 'People\configuration\ExitClearanceController@destroy')->name('people.exit-clearance.destroy');

      //  Resignation Reason Module configuration
      Route::get('/people/resignation-reasons','People\configuration\ResignationReasonController@index')->name('people.resignation-reason.index');
      Route::get('/people/resignation-reason/list','People\configuration\ResignationReasonController@list')->name('people.resignation-reason.list');
      Route::post('/people/resignation-reason/store','People\configuration\ResignationReasonController@store')->name('people.resignation_reasons.store');
      Route::post('/people/resignation-reason/update/{id?}','People\configuration\ResignationReasonController@update')->name('people.resignation-reasons.inlineUpdate');
      Route::delete('/people/resignation-reason/destroy/{id}','People\configuration\ResignationReasonController@destroy')->name('people.resignation-reasons.destroy');


      //Employee Reminder Module configuration
      Route::get('/people/reminder','People\configuration\EmployeeReminderController@index')->name('people.reminders.index');
      Route::get('/people/reminder/list','People\configuration\EmployeeReminderController@list')->name('people.reminders.list');
      Route::post('/people/reminder/store','People\configuration\EmployeeReminderController@store')->name('people.reminders.store');
      Route::post('/people/reminder/update/{id?}','People\configuration\EmployeeReminderController@update')->name('people.reminders.update');
      Route::delete('/people/reminder/destroy/{id}','People\configuration\EmployeeReminderController@destroy')->name('people.reminders.destroy');

      // Employee Increment Type Module
      Route::get('/people/increment-types','People\configuration\IncrementTypeController@index')->name('people.increment-types.index');
      Route::get('/people/increment-types/list','People\configuration\IncrementTypeController@list')->name('people.increment-types.list');
      Route::post('/people/increment-types/store','People\configuration\IncrementTypeController@store')->name('people.increment-types.store');
      Route::post('/people/increment-types/update/{id?}','People\configuration\IncrementTypeController@update')->name('people.increment-types.update');
      Route::delete('/people/increment-types/destroy/{id}','People\configuration\IncrementTypeController@destroy')->name('people.increment-types.destroy');


      // Employee Salary Increment Module
      // Sub List Routes
      Route::get('/people/salary-increment/list','People\SalaryIncrementController@index')->name('people.salary-increment.index');
      Route::get('people/salary-increment/employee/list', 'People\SalaryIncrementController@list')->name('people.salary-increment.employee.list');

      // grid Routes
      Route::get('/people/salary-increment','People\SalaryIncrementController@gridIndex')->name('people.salary-increment.grid-index');
      Route::get('people/salary-increment/employee/grid-view', 'People\SalaryIncrementController@employeeGridView')->name('people.salary-increment.employee.grid-view');

      Route::get('people/salary-increment/summary-view', 'People\SalaryIncrementController@summaryView')->name('people.salary-increment.summary-view');
      Route::post('people/salary-increment/summary-store', 'People\SalaryIncrementController@summaryStore')->name('people.salary-increment.summary-store');
      Route::post('people/salary-increment/bulk-action', 'People\SalaryIncrementController@bulkStore')->name('people.salary-increment.bulk-store');
      Route::post('people/salary-increment/bulk-update', 'People\SalaryIncrementController@bulkUpdate')->name('people.salary-increment.bulk-update');
      Route::post('people/salary-increment/bulk-update-status', 'People\SalaryIncrementController@bulkUpdateStatus')->name('people.salary-increment.bulk-update-status');
      Route::get('people/salary-increment/edit/{id}', 'People\SalaryIncrementController@edit')->name('people.salary-increment.edit');
      Route::post('people/salary-increment/update/{id}', 'People\SalaryIncrementController@update')->name('people.salary-increment.update');
      Route::get('people/salary-increment/view/{id}', 'People\SalaryIncrementController@viewDetail')->name('people.salary-increment.view');

      // Employee Salary Increment Module
      // Finance and Gm Module
      Route::get('people/salary-increment/summary-list', 'People\SalaryIncrementController@summaryIndex')->name('people.salary-increment.summary-list');
      Route::post('people/salary-increment/update', 'People\SalaryIncrementController@updateStatus')->name('people.salary-increment.update-status');
      Route::post('people/salary-increment/request-change', 'People\SalaryIncrementController@requestChange')->name('people.salary-increment.request-change');
      Route::post('people/salary-increment/request-hold', 'People\SalaryIncrementController@holdRequest')->name('people.salary-increment.hold-request');
      Route::get('people/salary-increment/download', 'People\SalaryIncrementController@downloadByFormate')->name('people.salary-increment.download');
      Route::post('people/salary-increment/send-letter', 'People\SalaryIncrementController@sendSalaryIncrementLetter')->name('people.salary-increment.send-letter');
      Route::get('people/salary-increment/{id}/download-letter', 'People\SalaryIncrementController@downloadSalaryIncrementLetter')->name('people.salary-increment.download-letter');

      Route::get('people/salary-increment-history', 'People\SalaryIncrementController@incrementHistory')->name('people.salary-increment.history-list');

      // Employee Advance Salary  Module
      Route::get('people/advance-salary','People\Employee\AdvanceSalaryController@index')->name('people.advance-salary.index');
      Route::get('people/advance-salary/list','People\Employee\AdvanceSalaryController@list')->name('people.advance-salary.list');
      Route::get('people/advance-salary/show/{id}','People\Employee\AdvanceSalaryController@show')->name('people.advance-salary.show');
      Route::post('people/advance-salary/payment-reschedule','People\Employee\AdvanceSalaryController@paymentReschedule')->name('people.advance-salary.payment-reschedule');
      Route::post('people/advance-salary/payment-interest-calculate','People\Employee\AdvanceSalaryController@paymentRescheduleCalculate')->name('people.advance-salary.payment-interest-calculate');
      Route::post('people/advance-salary/payment-reschedule-store','People\Employee\AdvanceSalaryController@paymentRescheduleStore')->name('people.advance-salary.payment-reschedule-store');
      Route::post('people/advance-salary/update-status','People\Employee\AdvanceSalaryController@updateStatus')->name('people.advance-salary.update-status');
Route::get('people/advance-salary/{id}/download-approval-pdf','People\Employee\AdvanceSalaryController@downloadApprovalPdf')->name('people.advance-salary.downloadApprovalPdf');


      // Employee Advance Salary Repayment Schedule  Module
      Route::get('people/advance-salary-repayment-tracker','People\Employee\AdvanceSalaryRepaymentTrackerController@index')->name('people.advance-salary-repayment-tracker.index');
      Route::get('people/advance-salary-repayment-tracker/list','People\Employee\AdvanceSalaryRepaymentTrackerController@list')->name('people.advance-salary-repayment-tracker.list');
      Route::get('people/advance-salary-repayment-tracker/show/{id}','People\Employee\AdvanceSalaryRepaymentTrackerController@show')->name('people.advance-salary-repayment-tracker.show');

      Route::post('people/advance-salary-repayment-tracker/update','People\Employee\AdvanceSalaryRepaymentTrackerController@update')->name('people.advance-salary-repayment-tracker.update');
      Route::post('people/advance-salary-repayment-tracker/addNote','People\Employee\AdvanceSalaryRepaymentTrackerController@addNote')->name('people.advance-salary-repayment-tracker.addNotes');
      Route::post('people/advance-salary-repayment-tracker/mark-as-complete/{id}','People\Employee\AdvanceSalaryRepaymentTrackerController@markAsComplete')->name('people.advance-salary-repayment-tracker.markAsComplete');


      Route::get('advance-salary-repayment-tracker/{id}/download-pdf', 'People\Employee\AdvanceSalaryRepaymentTrackerController@downloadPdf')
    ->name('people.advance-salary-repayment-tracker.downloadPdf');

      // Employee Notice Period configuration
      Route::get('/people/notice-period','People\configuration\NoticePeriodController@index')->name('people.notice-period.index');
      Route::get('/people/notice-period/list','People\configuration\NoticePeriodController@list')->name('people.notice-period.list');
      Route::post('/people/notice-period/store','People\configuration\NoticePeriodController@store')->name('people.notice-period.store');
      Route::post('/people/notice-period/update/{id?}','People\configuration\NoticePeriodController@update')->name('people.notice-period.update');
      Route::delete('/people/notice-period/delete/{id}','People\configuration\NoticePeriodController@destroy')->name('people.notice-period.destroy');

       //Employees management
       Route::get('/people/employees', 'People\Employee\EmployeeController@index')->name('people.employees');
       Route::get('/people/employees/create', 'People\Employee\EmployeeController@create')->name('people.employees.create');
       Route::post('/people/employees/store', 'People\Employee\EmployeeController@store')->name('people.employees.store');
      Route::get('/people/employees/grid', 'People\Employee\EmployeeController@fetchEmployeesGrid')->name('people.employees.grid');
       Route::get('/people/employees/list', 'People\Employee\EmployeeController@fetchEmployeesList')->name('people.employees.list');
       Route::get('/people/employees/details/{id}', 'People\Employee\EmployeeController@details')->name('people.employees.details');
       Route::post('/people/employees/extract-details', 'People\Employee\EmployeeController@extractDetails')->name('people.employees.extract-details');
       Route::post('/people/employees/setp-save', 'People\Employee\EmployeeController@saveStep')->name('save.employeeinfo.step');
       Route::post('/people/employees/draft', 'People\Employee\EmployeeController@getDraft')->name('get.employeeinfo.draft');
       // Disabled 2026-10-15: employee records are never deleted (Inactive is the only end state).
       // See ANKIT-REMAINING-2026-10-15.md section 1.
       // Route::post('/people/employees/delete', 'People\Employee\EmployeeController@delete')->name('employee.delete');
       Route::post('/people/employees/update-location', 'People\Employee\EmployeeController@updateLocation')->name('people.employees.updateLocation');
       // Update profile / full-length photo on an existing employee. Plugs
       // the gap that forced HR to re-create an employee just to replace a
       // wrongly-uploaded picture (DR-485 on live, PDF saved as photo).
       Route::post('/people/employees/update-profile-picture', 'People\Employee\EmployeeController@updateProfilePicture')->name('people.employees.updateProfilePicture');
       Route::post('/people/employees/activate', 'People\Employee\EmployeeController@activate')->name('people.employees.activate');
      // Disabled 2026-10-14: employee records are never deleted, and bulk delete is removed (founder, batch-2 notes Part 7 §1). Single delete stays pending the founder's wipe-scope decision.
      // Route::post('/people/employees/bulk-delete', 'People\Employee\EmployeeController@bulkDelete')->name('employee.bulk.delete');
      Route::post('/people/employees/send-credentials', 'People\Employee\EmployeeController@sendCredentials')->name('people.employee.send-credentials');
      Route::get('/people/employees/{employeeId}/emergency-contacts', 'People\Employee\EmergencyContactController@index')->whereNumber('employeeId')->name('people.employee.emergency-contacts');
      Route::post('/people/employees/{employeeId}/emergency-contacts', 'People\Employee\EmergencyContactController@store')->whereNumber('employeeId')->name('people.employee.emergency-contacts.store');
      Route::delete('/people/employees/{employeeId}/emergency-contacts/{id}', 'People\Employee\EmergencyContactController@destroy')->whereNumber('employeeId')->whereNumber('id')->name('people.employee.emergency-contacts.destroy');
      Route::post('/people/employees/send-all-credentials', 'People\Employee\EmployeeController@sendAllCredentials')->name('people.employee.send-all-credentials');
      Route::post('/people/employees/{id}/send-employment-verification-letter', 'People\Employee\EmployeeController@sendEmploymentVerificationLetter')->name('people.employees.sendEmploymentVerificationLetter');



       Route::get('people/employee/department-by-dision', 'People\Employee\EmployeeController@getDepartmentByDivision')->name('people.getDepartmentsByDivision');
       Route::get('people/employee/section-by-department', 'People\Employee\EmployeeController@getSectionByDepartment')->name('people.getSectionByDepartment');
       Route::get('people/employee/position-by-section', 'People\Employee\EmployeeController@getPositionBySection')->name('people.getPositionBySection');
       Route::get('people/employee/get-reporting-person', 'People\Employee\EmployeeController@getReportingPerson')->name('people.getReportingPerson');
       Route::get('people/employee/get-benifit-grid', 'People\Employee\EmployeeController@getBenefitGridByPosition')->name('people.getBenefitGridByPosition');
       // Look up benefit-grid entitlements by the level (emp_grade) directly —
       // used when HR overrides the auto-picked level on the create form.
       Route::get('people/employee/get-benifit-grid-by-level', 'People\Employee\EmployeeController@getBenefitGridByLevel')->name('people.getBenefitGridByLevel');



       Route::post('/people/employees/export-selected', 'People\Employee\EmployeeController@exportSelected')->name('people.employees.export');
       Route::post('/people/employee/assign-team', 'People\Employee\EmployeeController@assignToTeam')->name('people.employees.assign-team');
       Route::post('/people/employee/change-status', 'People\Employee\EmployeeController@changeStatus')->name('people.employee.change-status');
       Route::post('/people/employee/update-personal', 'People\Employee\EmployeeController@updatePersonal')->name('employee.update.personal');
       Route::post('/people/employee/update-contacts', 'People\Employee\EmployeeController@updateContacts')->name('employee.update.contacts');
       Route::post('/people/employee/update-emergency-contacts', 'People\Employee\EmployeeController@updateEmergencyContacts')->name('employee.update.emergency-contacts');
       Route::post('/people/employee/update-additional-info', 'People\Employee\EmployeeController@updateAdditionalInfo')->name('employee.update.additional-info');
       Route::post('/people/employee/update-employment-data', 'People\Employee\EmployeeController@updateEmploymentData')->name('employee.update.employment-data');
       // Paginated audit log for the Employment tab (sensitive-data
       // change trail).
       Route::get('/people/employee/employment-logs', 'People\Employee\EmployeeController@employmentLogs')->name('people.employees.employment-logs');
      Route::post('/people/employee/update-salary', 'People\Employee\EmployeeController@updateSalary')->name('employee.update.salary');

       Route::post('/people/employee/update-education/{id}', 'People\Employee\EmployeeController@updateEducationDetails')->name('employee.update.eduDetails');
       Route::post('/people/employee/add-education', 'People\Employee\EmployeeController@addEducationDetails')->name('employee.store.eduDetails');
       Route::post('/people/employee/update-experiance/{id}', 'People\Employee\EmployeeController@updateExperianceDetails')->name('employee.update.expDetails');
       Route::post('/people/employee/add-experiance', 'People\Employee\EmployeeController@addExperianceDetails')->name('employee.store.expDetails');
       Route::post('/people/employee/update-expiry-doc-details', 'People\Employee\EmployeeController@updateExpiryDocuments')->name('employee.update.expiryDocuments');
       Route::post('/people/employee/update-travel-quota', 'People\Employee\EmployeeController@updateTravelQuota')->name('employee.update.travelQuota');
      Route::post('/people/employee/add-bank-details', 'People\Employee\EmployeeController@addBankDetails')->name('employee.store.bankDetails');
       Route::post('/people/employee/update-bank-details/{id}', 'People\Employee\EmployeeController@updateBankDetails')->name('employee.update.bankDetails');

       //Probation Sub Module Start
       Route::get('/people/probation', 'People\Probation\ProbationController@index')->name('people.probation');
       Route::get('/people/probation/details/{id}', 'People\Probation\ProbationController@details')->name('people.probation.details');
       Route::post('/people/probation/confirm-probation/{id}',  'People\Probation\ProbationController@confirmProbation')->name('confirm.probation');
       Route::post('/people/probation/fail-probation/{id}', 'People\Probation\ProbationController@failProbation')->name('fail.probation');
       Route::post('/people/probation/extend-probation/{id}', 'People\Probation\ProbationController@extendProbation')->name('extend.probation');
       Route::post('/people/probation/send-letter', 'People\Probation\ProbationController@sendProbationLetter')->name('probation.send-letter');
       Route::post('/people/probation/letter-template', 'People\Probation\ProbationController@letterTamplate')->name('probation.letter-template');
       Route::get('/people/probation/email-template-index', 'People\Probation\ProbationController@ProbationEmailTamplateIndex')->name('probation.EmailTamplateIndex');
       Route::post('/people/probation/get-probation-letter-template', 'People\Probation\ProbationController@GetEmailTamplate')->name('probation.GetEmailTamplate');
       Route::get('/people/probation/{id}/probation-export', 'People\Probation\ProbationController@exportProbationPdf')->name('employee.probation.export');

       //Probation Sub Module End

         //Transfer Management
         Route::get('/people/transfer/request-initiate', 'People\Transfer\TransferController@index')->name('people.transfer.initiate');
         Route::post('/people/transfer/store-transfer', 'People\Transfer\TransferController@store')->name('people.transfer.store');
         Route::get('/people/transfer/list', 'People\Transfer\TransferController@list')->name('people.transfer.list');
         Route::post('people/employee/transfer-history', 'People\Transfer\TransferController@getEmployeeTransferHistory')->name('employee.transfer.history');
         Route::post('people/employee/transfer-stats', 'People\Transfer\TransferController@getTransferStats')->name('employee.transfer.stats');
         Route::post('people/employee/transfer-type-chart', 'People\Transfer\TransferController@getTransferTypeStats')->name('employee.transfer.type.chart');
         Route::post('people/transfer/check-budget', 'People\Transfer\TransferController@checkBudget')->name('transfer.checkBudget');
         Route::post('people/transfer/get-reporting-managers', 'People\Transfer\TransferController@getReportingManagers')->name('resort.get.reporting_managers');
         Route::post('people/transfer/get-position-budget', 'People\Transfer\TransferController@getPositionBudgetInfo')->name('transfer.positionBudget');
         Route::get('/people/transfer/history', 'People\Transfer\TransferController@history')->name('people.transfer.history');
         Route::get('/people/transfer/{id}/download-letter', 'People\Transfer\TransferController@downloadTransferLetter')->name('people.transfer.download-letter');
         Route::get('/people/transfer/{id}/preview-letter',  'People\Transfer\TransferController@previewTransferLetter')->name('people.transfer.preview-letter');
         Route::post('/people/transfer/{id}/send-letter',    'People\Transfer\TransferController@sendTransferLetter')->name('people.transfer.send-letter');
         Route::get('/people/transfer/{id}/details', 'People\Transfer\TransferController@show')->name('people.transfer.show');
         Route::post('people/transfer/{id}/{action}', 'People\Transfer\TransferController@handleApproval')->name('people.transfer.handle-approval')->where('id', '[0-9]+');



         //Transfer management End

        //  Info Update Module Start
          Route::get('people/info-update/index','People\Employee\InfoUpdateController@index')->name('people.info-update.index');
          Route::get('people/info-update/list','People\Employee\InfoUpdateController@list')->name('people.info-update.list');
          Route::get('people/info-update/show/{id}','People\Employee\InfoUpdateController@show')->name('people.info-update.show');
          Route::post('people/info-update/status','People\Employee\InfoUpdateController@statusChange')->name('people.info-update.status-change');
          Route::post('people/info-update/rejected','People\Employee\InfoUpdateController@rejectRequest')->name('people.info-update.request-rejected');

        //  Info Update Module  End


        //OnBoarding start
        //Template creation
        Route::get('people/onboarding/config','People\Onboarding\OnboardingController@config')->name('people.onboarding.config');
        Route::get('people/onboarding/create','People\Onboarding\OnboardingController@index')->name('people.onboarding.index');
        Route::get('people/onboarding/itinerary-template/create', 'People\Onboarding\OnboardingController@create')->name('onboarding.itinerary-template.create');
        Route::post('people/onboarding/itinerary-template/store', 'People\Onboarding\OnboardingController@store')->name('onboarding.itinerary-template.store');
        Route::get('people/onboarding/itinerary-template/list', 'People\Onboarding\OnboardingController@list')->name('onboarding.itinerary-template.list');
        Route::get('people/onboarding/itinerary-template/edit/{id}', 'People\Onboarding\OnboardingController@edit')->name('onboarding.itinerary-template.edit');
        Route::post('people/onboarding/itinerary-template/update/{id}', 'People\Onboarding\OnboardingController@update')->name('onboarding.itinerary-template.update');
        Route::delete('people/onboarding/itinerary-template/destroy/{id?}', 'People\Onboarding\OnboardingController@destroy')->name('onboarding.itinerary-template.destroy');

       //notification events
      Route::get('/people/onboarding/events','People\Onboarding\OnboardingController@events')->name('onboarding.events');
      Route::post('/people/onboarding/events/store','People\Onboarding\OnboardingController@storeEvents')->name('onboarding.events.store');
      Route::post('/people/onboarding/events/update/{id?}','People\Onboarding\OnboardingController@updateEvent')->name('onboarding.events.inlineUpdate');
      Route::delete('/people/onboarding/events/destroy/{id}','People\Onboarding\OnboardingController@destroyEvent')->name('onboarding.events.destroy');

      Route::post('people/onboarding/cultuarl-insights/store', 'People\Onboarding\OnboardingController@storeOrUpdateCI')->name('onboarding.cultural_insights.storeOrUpdate');
      Route::post('people/onboarding/dos-donts/store', 'People\Onboarding\OnboardingController@storeDosDonts')->name('onboarding.dos_donts.store');

      //Itinerary Creation
      Route::get('people/onboarding/itinerary/get-upcoming-employees', 'People\Onboarding\OnboardingController@getupcomingEmployees')->name('people.onboarding.upcoming_employees');
      Route::post('people/onboarding/convert-applicant', 'People\Onboarding\OnboardingController@convertApplicant')->name('people.onboarding.convertApplicant');
      Route::post('people/onboarding/verify-credentials', 'People\Onboarding\OnboardingController@verifyCredentials')->name('people.onboarding.verifyCredentials'); // CR 4
      Route::post('/get-templates-for-employees', 'People\Onboarding\OnboardingController@getTemplatesForEmployees')->name('people.onboarding.getTemplatesForEmployees');

      Route::post('/people/onboarding/get-employee-details', 'People\Onboarding\OnboardingController@getEmployeeDetails')
    ->name('people.onboarding.getEmployeeDetails');

    Route::post('/people/onboarding/get-participant-details', 'People\Onboarding\OnboardingController@getParticipantDetails')
    ->name('people.onboarding.getParticipantDetails');

    Route::post('/people/onboarding/itinerary/store', 'People\Onboarding\OnboardingController@storeItinerary')
    ->name('people.onboarding.itinerary.store');
    Route::get('/people/onboarding/itinerary/list', 'People\Onboarding\OnboardingController@itiernaries')
    ->name('people.onboarding.itinerary.list');

    Route::get('/people/onboarding/itinerary/viewDetails/{id}', 'People\Onboarding\OnboardingController@viewItineraryDetails')
    ->name('people.onboarding.itinerary.viewDetails');

    Route::get('/people/onboarding/itinerary/edit/{id}', 'People\Onboarding\OnboardingController@editItinerary')
    ->name('people.onboarding.itinerary.edit');
    Route::post('/people/onboarding/itinerary/update/{id}', 'People\Onboarding\OnboardingController@updateItinerary')
    ->name('people.onboarding.itinerary.update');
    Route::post('/people/onboarding/check-meeting-conflicts',
    'People\Onboarding\OnboardingController@checkMeetingConflicts')
    ->name('people.onboarding.checkMeetingConflicts');

      //OnBoarding  end

      //Organization Chart
      Route::get('/people/organization-chart', 'People\OrgChart\OrganizationChartController@index')->name('people.org-chart');
      Route::get('/people/organization-chart/get-employees', 'People\OrgChart\OrganizationChartController@getEmployees')->name('people.org-chart.getEmployees');

    // New routes for enhanced PDF support
      Route::get('/people/organization-chart/image-base64', 'People\OrgChart\OrganizationChartController@getImageAsBase64')->name('people.org-chart.getImageBase64');
      Route::post('/people/organization-chart/bulk-images-base64', 'People\OrgChart\OrganizationChartController@getBulkImagesAsBase64')->name('people.org-chart.getBulkImagesBase64');
    //Organization Chart Export End

    //Employee Resignation
      Route::get('/people/employee-resignation', 'People\Employee\EmployeeResignationController@index')->name('people.employee-resignation.index');
      Route::get('/people/employee-resignation/show/{id}', 'People\Employee\EmployeeResignationController@show')->name('people.employee-resignation.show');
      Route::post('people/employee-resignation/status-update', 'People\Employee\EmployeeResignationController@updateStatus')->name('people.employee-resignation.status-update');
      Route::post('people/employee-resignation/withdraw-decision', 'People\Employee\EmployeeResignationController@withdrawDecision')->name('people.employee-resignation.withdraw-decision');
      Route::get('people/employee-resignation/{id}/download-approval-pdf', 'People\Employee\EmployeeResignationController@downloadApprovalPdf')->name('people.employee-resignation.downloadApprovalPdf');
      Route::post('/people/employee-resignation/schedule-meeting', 'People\Employee\EmployeeResignationController@scheduleMeeting')->name('people.employee-resignation.schedule-meeting');


    //Exit Clearance
      Route::get('/people/exit-clearance', 'People\ExitClearance\ExitClearanceController@index')->name('people.exit-clearance');
      Route::get('/people/exit-clearance/view-details/{id}', 'People\ExitClearance\ExitClearanceController@viewDetails')->name('people.exit-clearance.viewDetails');
      Route::post('people/exit-clearance/assignments-submit-department', 'People\ExitClearance\ExitClearanceController@assignmentSubmitDepartment')->name('people.exit-clearance.assignmentSubmitDepartment');

      Route::get('people/exit-clearance/employee-form-assign/{id}', 'People\ExitClearance\ExitClearanceController@employeeFormAssignment')->name('people.exit-clearance.employeeFormAssignment');
      Route::post('people/exit-clearance/assignments-submit-employee', 'People\ExitClearance\ExitClearanceController@assignmentSubmitEmployee')->name('people.exit-clearance.assignmentSubmitEmployee');

      Route::get('people/exit-clearance/employee-form-assigned-view/{id}', 'People\ExitClearance\ExitClearanceController@employeeFormAssignmentShow')->name('people.exit-clearance.employeeFormAssignmentShow');
      Route::post('people/exit-clearance/assignment/{id}/update', 'People\ExitClearance\ExitClearanceController@updateAssignment')->name('people.exit-clearance.assignment.update');
      Route::post('people/exit-clearance/employee-departure-arrangment/{id}', 'People\ExitClearance\ExitClearanceController@employeeDepartureArrangement')->name('people.exit-clearance.employeeDepartureArrangement');
      Route::post('people/exit-clearance/mark-as-complete/{id}', 'People\ExitClearance\ExitClearanceController@markAsComplete')->name('people.exit-clearance.markAsComplete');

      Route::get('people/exit-clearance/department-form/{id}', 'People\ExitClearance\ExitClearanceController@departmentForm')->name('people.exit-clearance.department-form');
      Route::post('people/exit-clearance/department-response-store', 'People\ExitClearance\ExitClearanceController@departmentFormResponseStore')->name('people.exit-clearance.department-response-store');
      Route::post('people/exit-clearance/employee-response-store', 'People\ExitClearance\ExitClearanceController@employeeFormResponseStore')->name('people.exit-clearance.employee-response-store');

      Route::post('people/exit-clearance/employee-certificate/{id}', 'People\ExitClearance\ExitClearanceController@employementCertificate')->name('people.exit-clearance.employement-certificate');
      Route::post('people/exit-clearance/draft-letter/{id}', 'People\ExitClearance\ExitClearanceController@draftLetter')->name('people.exit-clearance.draft-letter');
      Route::post('people/exit-clearance/send-reminder/{id}', 'People\ExitClearance\ExitClearanceController@sendReminder')->name('people.exit-clearance.sendReminder');

      Route::get('people/exit-clearance/get-status', 'People\ExitClearance\ExitClearanceController@getStatus')->name('people.exit-clearance.get-status');
    // Exit Clearance End


      //Initial Liability Estimation
      Route::get('/people/initial-liability-estimation', 'People\Liability\LiabilityEstimationController@index')->name('people.liability.index');

      Route::get('/people/initial-liability-estimation/add-cost', 'People\Liability\LiabilityEstimationController@addCost')->name('people.liability.addCost');
      Route::post('/people/initial-liability-estimation/add-cost', 'People\Liability\LiabilityEstimationController@storeCost')->name('people.liability.storeCost');
      // POST: the table sends one column per cost line, which overflows nginx's URL limit (414) as a GET.
      Route::match(['get', 'post'], '/people/initial-liability-estimation/get-data', 'People\Liability\LiabilityEstimationController@getLiabilityData')->name('people.liabilities.data');

      Route::get('/people/initial-liability-estimation/get-employee-data/{empId}', 'People\Liability\LiabilityEstimationController@getLiabilityEmployeeData')->name('people.liabilities.emp-data');
      //End of Initial Liability Estimation

      //SOS Module Start
    Route::get('sos/configuration', 'SOS\ConfigurationController@index')->name('sos.config.index');

    // SOS roles and permission
    Route::post('sos/roles-permission/store', 'SOS\ConfigurationController@SOSRolesAndPermissionStore')->name('sos.config.SOSRolesAndPermissionStore');
    Route::get('sos/roles-permission/index', 'SOS\ConfigurationController@IndexSOSRolesAndPermission')->name('sos.config.IndexSOSRolesAndPermission');
    Route::put('sos/roles-permission/update/{id?}', 'SOS\ConfigurationController@SOSRoleAndPerminlineUpdate')->name('sos.config.SOSRoleAndPerminlineUpdate');
    Route::delete('sos/roles-permission/destroy/{id}', 'SOS\ConfigurationController@SOSRolesAndPermissionDestory')->name('sos.config.SOSRolesAndPermissionDestory');

    // SOS team management
    Route::post('sos/team-management/store', 'SOS\ConfigurationController@SOSTeamStore')->name('sos.config.SOSTeamStore');
    Route::get('sos/team-management/index', 'SOS\ConfigurationController@IndexSOSTeamManagement')->name('sos.config.IndexSOSTeamManagement');
    Route::put('sos/team-management/inline-update/{id?}', 'SOS\ConfigurationController@SOSTeamManagementinlineUpdate')->name('sos.config.SOSTeamManagementinlineUpdate');
    Route::delete('sos/team-management/destroy/{id}', 'SOS\ConfigurationController@SOSTeamManagementDestory')->name('sos.config.SOSTeamManagementDestory');
    Route::get('sos/team-management/view-details/{id}', 'SOS\ConfigurationController@team_details')->name('sos.team.detail');
    Route::get('sos/team-management/list-details/{id}', 'SOS\ConfigurationController@get_team_details')->name('sos.team.getTeamDetails');
    Route::put('sos/team-member/inline-update/{id?}', 'SOS\ConfigurationController@SOSTeamMemberinlineUpdate')->name('sos.config.SOSTeamMemberinlineUpdate');
    Route::delete('sos/team-member/destroy/{id}', 'SOS\ConfigurationController@SOSTeamMemberDestory')->name('sos.config.SOSTeamMemberDestory');
    Route::get('sos/team-member/{id}/edit', 'SOS\ConfigurationController@getTeamData')->name('sos.team.edit');
    Route::post('sos/team-member/update/{id}', 'SOS\ConfigurationController@update_team_details')->name('sos.team.update');

    //SOS Emergency types
    Route::post('sos/emergency-type/store', 'SOS\ConfigurationController@SOSEmergencyTypeStore')->name('sos.config.SOSEmergencyTypeStore');
    Route::get('sos/emergency-type/index', 'SOS\ConfigurationController@IndexSOSEmergencyTypes')->name('sos.config.IndexSOSEmergencyTypes');
    Route::delete('sos/emergency-type/destroy/{id}', 'SOS\ConfigurationController@SOSEmergencyTypesDestory')->name('sos.config.SOSEmergencyTypesDestory');
    Route::post('sos/emergency-type/update/{id}', 'SOS\ConfigurationController@updateEmergencyTypes')->name('sos.emergencyType.update');

    // SOS Emergency Contact Numbers (Police/Fire/MNDF, used by the mobile Receive SOS screen's Call buttons)
    Route::post('sos/emergency-contacts/store', 'SOS\ConfigurationController@EmergencyContactsStore')->name('sos.config.EmergencyContactsStore');
    Route::post('sos/approvers/store', 'SOS\ConfigurationController@SOSApproversStore')->name('sos.config.SOSApproversStore');

    // SOS Dashboard
    Route::get('sos/dashboard', 'SOS\DashboardController@index')->name('sos.dashboard.index');
    Route::delete('sos/destroy/{id}', 'SOS\DashboardController@destroy')->name('sos.emergency.destroy');
    Route::post('sos/update-status', 'SOS\DashboardController@updateStatus')->name('sos.emergency.update.status');
    Route::get('sos/view-details/{id}', 'SOS\DashboardController@view')->name('sos.emergency.view');
    Route::get('sos/view-team-activity/{id}', 'SOS\DashboardController@viewTeamActivityDetails')->name('sos.viewTeamActivityDetails');
    // Route::get('sos/team-activity-get', 'SOS\DashboardController@viewTeamActivityDetails')->name('sos.viewTeamActivityDetails');
    Route::post('sos/filter-team-activity/{id?}', 'SOS\DashboardController@filterTeamActivityDetails')->name('sos.filterTeamActivityDetails');
    Route::get('sos/view-employee-safety-status/{id}', 'SOS\DashboardController@viewEmployeeSafetyDetails')->name('sos.viewEmployeeSafetyDetails');
    Route::post('sos/filter-employee-status/{id?}', 'SOS\DashboardController@filterEmployeeSafetyDetails')->name('sos.filterEmployeeSafetyDetails');
    Route::post('sos/update-mass-instruction', 'SOS\DashboardController@updateMassInstruction')->name('sos.updateMassInstruction');
    Route::get('sos/mass-instruction-history/{id?}', 'SOS\DashboardController@massInstructionHistory')->name('sos.massInstructionHistory');
    // Employee live location
    Route::get('sos/employees-live-location/{id}', 'SOS\DashboardController@showMap')->name('sos.showMap');
    Route::post('sos/filter-map-employee-list/{id?}', 'SOS\DashboardController@filterMapEmployeeList')->name('sos.filterMapEmployeeList');
    // SO-01: sos.employeeLiveLocations pointed at DashboardController@getLiveEmployeeLocations,
    // a method that doesn't exist anywhere in the controller (would 500 if ever hit) and isn't
    // referenced by any view/JS — dead route, removed rather than implemented (YAGNI). Live
    // location auto-refresh is served by filterMapEmployeeList/showMap above.


    //SOS Module end


    Route::get('report/index', 'ReportController@index')->name('resort.report.index');


    Route::get('report/create', 'ReportController@create')->name('reports.create');

    Route::post('report', 'ReportController@store')->name('reports.store');

    Route::get('report/show/{id}', 'ReportController@show')->name('reports.show');
    Route::post('report/fetch-data', 'ReportController@FetchReportData')->name('reports.FetchReportData');

     Route::get('report/export', 'ReportController@export')->name('report.export');


    Route::get('report/edit/{id}', 'ReportController@edit')->name('reports.edit');
    Route::post('report/update/{id}', 'ReportController@update')->name('reports.update'); // QA M2: edit saves the same report

    Route::post('report/ai-inside', 'ReportController@AiInsideReport')->name('reports.AiInsideReport');

    // Predefined Workforce Planning reports (Option B — computed, dept-scoped).
    Route::get('report/workforce-planning', 'WorkforcePlanningReportController@index')->name('resort.report.wfp.index');
    Route::post('report/workforce-planning/run', 'WorkforcePlanningReportController@run')->name('resort.report.wfp.run');
    Route::post('report/workforce-planning/export', 'WorkforcePlanningReportController@export')->name('resort.report.wfp.export');
    Route::post('report/workforce-planning/insights', 'WorkforcePlanningReportController@insights')->name('resort.report.wfp.insights');

    // Predefined Payroll reports (Option B — computed, dept-scoped).
    Route::get('report/payroll', 'PayrollReportController@index')->name('resort.report.payroll.index');
    Route::post('report/payroll/run', 'PayrollReportController@run')->name('resort.report.payroll.run');
    Route::post('report/payroll/export', 'PayrollReportController@export')->name('resort.report.payroll.export');
    Route::post('report/payroll/insights', 'PayrollReportController@insights')->name('resort.report.payroll.insights');

    // Predefined Visa / Immigration reports (Option B — computed, dept-scoped).
    Route::get('report/visa', 'Visa\VisaReportController@index')->name('resort.report.visa.index');
    Route::post('report/visa/run', 'Visa\VisaReportController@run')->name('resort.report.visa.run');
    Route::post('report/visa/export', 'Visa\VisaReportController@export')->name('resort.report.visa.export');
    Route::post('report/visa/insights', 'Visa\VisaReportController@insights')->name('resort.report.visa.insights');

    // Predefined File Management reports (Option B — computed, dept-scoped).
    Route::get('report/file-management', 'FileManagementReportController@index')->name('resort.report.filemgmt.index');
    Route::post('report/file-management/run', 'FileManagementReportController@run')->name('resort.report.filemgmt.run');
    Route::post('report/file-management/export', 'FileManagementReportController@export')->name('resort.report.filemgmt.export');
    Route::post('report/file-management/insights', 'FileManagementReportController@insights')->name('resort.report.filemgmt.insights');

    // Predefined Survey reports (Option B).
    Route::get('report/survey', 'SurveyReportController@index')->name('resort.report.survey.index');
    Route::post('report/survey/run', 'SurveyReportController@run')->name('resort.report.survey.run');
    Route::post('report/survey/export', 'SurveyReportController@export')->name('resort.report.survey.export');
    Route::post('report/survey/insights', 'SurveyReportController@insights')->name('resort.report.survey.insights');

    // Predefined Learning & Development reports (Option B).
    Route::get('report/learning', 'LearningReportController@index')->name('resort.report.learning.index');
    Route::post('report/learning/run', 'LearningReportController@run')->name('resort.report.learning.run');
    Route::post('report/learning/export', 'LearningReportController@export')->name('resort.report.learning.export');
    Route::post('report/learning/insights', 'LearningReportController@insights')->name('resort.report.learning.insights');

    // Predefined Grievance & Disciplinary reports (Option B).
    Route::get('report/grievance', 'GrievanceReportController@index')->name('resort.report.grievance.index');
    Route::post('report/grievance/run', 'GrievanceReportController@run')->name('resort.report.grievance.run');
    Route::post('report/grievance/export', 'GrievanceReportController@export')->name('resort.report.grievance.export');
    Route::post('report/grievance/insights', 'GrievanceReportController@insights')->name('resort.report.grievance.insights');

    // Predefined Incident Management reports (Option B).
    Route::get('report/incident', 'IncidentReportController@index')->name('resort.report.incident.index');
    Route::post('report/incident/run', 'IncidentReportController@run')->name('resort.report.incident.run');
    Route::post('report/incident/export', 'IncidentReportController@export')->name('resort.report.incident.export');
    Route::post('report/incident/insights', 'IncidentReportController@insights')->name('resort.report.incident.insights');

    // Predefined Accommodation reports (Option B).
    Route::get('report/accommodation', 'AccommodationReportController@index')->name('resort.report.accommodation.index');
    Route::post('report/accommodation/run', 'AccommodationReportController@run')->name('resort.report.accommodation.run');
    Route::post('report/accommodation/export', 'AccommodationReportController@export')->name('resort.report.accommodation.export');
    Route::post('report/accommodation/insights', 'AccommodationReportController@insights')->name('resort.report.accommodation.insights');

    // Predefined SOS / Emergency reports (Option B).
    Route::get('report/sos', 'SosReportController@index')->name('resort.report.sos.index');
    Route::post('report/sos/run', 'SosReportController@run')->name('resort.report.sos.run');
    Route::post('report/sos/export', 'SosReportController@export')->name('resort.report.sos.export');
    Route::post('report/sos/insights', 'SosReportController@insights')->name('resort.report.sos.insights');

    // Predefined Compliance reports (Option B).
    Route::get('report/compliance', 'ComplianceReportController@index')->name('resort.report.compliance.index');
    Route::post('report/compliance/run', 'ComplianceReportController@run')->name('resort.report.compliance.run');
    Route::post('report/compliance/export', 'ComplianceReportController@export')->name('resort.report.compliance.export');
    Route::post('report/compliance/insights', 'ComplianceReportController@insights')->name('resort.report.compliance.insights');

    // Predefined People Management – Onboarding reports (Option B).
    Route::get('report/onboarding', 'OnboardingReportController@index')->name('resort.report.onboarding.index');
    Route::post('report/onboarding/run', 'OnboardingReportController@run')->name('resort.report.onboarding.run');
    Route::post('report/onboarding/export', 'OnboardingReportController@export')->name('resort.report.onboarding.export');
    Route::post('report/onboarding/insights', 'OnboardingReportController@insights')->name('resort.report.onboarding.insights');

    // Predefined People Management – Employee Master reports (Option B).
    Route::get('report/employee', 'EmployeeMasterReportController@index')->name('resort.report.employee.index');
    Route::post('report/employee/run', 'EmployeeMasterReportController@run')->name('resort.report.employee.run');
    Route::post('report/employee/export', 'EmployeeMasterReportController@export')->name('resort.report.employee.export');
    Route::post('report/employee/insights', 'EmployeeMasterReportController@insights')->name('resort.report.employee.insights');

    // Predefined People Management – Announcement reports (Option B).
    Route::get('report/announcement', 'AnnouncementReportController@index')->name('resort.report.announcement.index');
    Route::post('report/announcement/run', 'AnnouncementReportController@run')->name('resort.report.announcement.run');
    Route::post('report/announcement/export', 'AnnouncementReportController@export')->name('resort.report.announcement.export');
    Route::post('report/announcement/insights', 'AnnouncementReportController@insights')->name('resort.report.announcement.insights');

    // Predefined People Management – Probation reports (Option B).
    Route::get('report/probation', 'ProbationReportController@index')->name('resort.report.probation.index');
    Route::post('report/probation/run', 'ProbationReportController@run')->name('resort.report.probation.run');
    Route::post('report/probation/export', 'ProbationReportController@export')->name('resort.report.probation.export');
    Route::post('report/probation/insights', 'ProbationReportController@insights')->name('resort.report.probation.insights');

    // Predefined People Management – Promotion reports (Option B).
    Route::get('report/promotion', 'PromotionReportController@index')->name('resort.report.promotion.index');
    Route::post('report/promotion/run', 'PromotionReportController@run')->name('resort.report.promotion.run');
    Route::post('report/promotion/export', 'PromotionReportController@export')->name('resort.report.promotion.export');
    Route::post('report/promotion/insights', 'PromotionReportController@insights')->name('resort.report.promotion.insights');

    // Predefined People Management – Transfer reports (Option B).
    Route::get('report/transfer', 'TransferReportController@index')->name('resort.report.transfer.index');
    Route::post('report/transfer/run', 'TransferReportController@run')->name('resort.report.transfer.run');
    Route::post('report/transfer/export', 'TransferReportController@export')->name('resort.report.transfer.export');
    Route::post('report/transfer/insights', 'TransferReportController@insights')->name('resort.report.transfer.insights');

    // Predefined People Management – Salary Increment reports (Option B).
    Route::get('report/salary-increment', 'SalaryIncrementReportController@index')->name('resort.report.salary_increment.index');
    Route::post('report/salary-increment/run', 'SalaryIncrementReportController@run')->name('resort.report.salary_increment.run');
    Route::post('report/salary-increment/export', 'SalaryIncrementReportController@export')->name('resort.report.salary_increment.export');
    Route::post('report/salary-increment/insights', 'SalaryIncrementReportController@insights')->name('resort.report.salary_increment.insights');

    // Predefined People Management – Salary Advance & Loan reports (Option B).
    Route::get('report/salary-advance-loan', 'SalaryAdvanceLoanReportController@index')->name('resort.report.salary_advance_loan.index');
    Route::post('report/salary-advance-loan/run', 'SalaryAdvanceLoanReportController@run')->name('resort.report.salary_advance_loan.run');
    Route::post('report/salary-advance-loan/export', 'SalaryAdvanceLoanReportController@export')->name('resort.report.salary_advance_loan.export');
    Route::post('report/salary-advance-loan/insights', 'SalaryAdvanceLoanReportController@insights')->name('resort.report.salary_advance_loan.insights');

    // Predefined People Management – Resignation & Exit Clearance reports (Option B).
    Route::get('report/resignation-exit', 'ResignationExitReportController@index')->name('resort.report.resignation_exit.index');
    Route::post('report/resignation-exit/run', 'ResignationExitReportController@run')->name('resort.report.resignation_exit.run');
    Route::post('report/resignation-exit/export', 'ResignationExitReportController@export')->name('resort.report.resignation_exit.export');
    Route::post('report/resignation-exit/insights', 'ResignationExitReportController@insights')->name('resort.report.resignation_exit.insights');


    Route::delete('report/{id}', 'ReportController@destroy')->name('reports.destroy');

    Route::get('/get/updated-data','WorkforcePlanningDashboardController@getUpdatedData')->name('resort.occupancy.getUpdatedData');

    Route::get('/people/compliance', 'People\Compliances\ComplianceController@index')->name('people.compliance.index');
    Route::get('/people/compliance/list', 'People\Compliances\ComplianceController@list')->name('people.compliance.list');
    Route::get('/people/compliance/run','People\Compliances\ComplianceController@checkCompliance')->name('people.compliance.run');
    // Bulk re-enrich the last N compliance rows via the AI helper.
    // Used by the "Regenerate AI" button on the list page.
    Route::post('/people/compliance/regenerate-ai','People\Compliances\ComplianceController@regenerateAi')->name('people.compliance.regenerateAi');
    // Run the AI-only anomaly scan (Layer 2) — separate from the rules engine.
    Route::post('/people/compliance/anomaly-scan','People\Compliances\ComplianceController@runAnomalyScan')->name('people.compliance.anomalyScan');
    Route::post('/people/compliance/dismiss/{id}','People\Compliances\ComplianceController@DismissCompliance')->name('people.compliances.dismiss');
    Route::post('/people/compliance/restore/{id}','People\Compliances\ComplianceController@RestoreCompliance')->name('people.compliances.restore');
    Route::post('/people/compliance/snooze/{id}','People\Compliances\ComplianceController@SnoozeCompliance')->name('people.compliances.snooze');
    Route::post('/people/compliance/resolve/{id}','People\Compliances\ComplianceController@ResolveCompliance')->name('people.compliances.resolve');
    Route::get('/people/compliance/events/{id}','People\Compliances\ComplianceController@events')->name('people.compliance.events');
    Route::get('/people/compliance/counts','People\Compliances\ComplianceController@counts')->name('people.compliance.counts');
    Route::get('/people/compliance/reminders/{id}','People\Compliances\ComplianceController@reminders')->name('people.compliance.reminders');
    Route::get('/people/compliance/download','People\Compliances\ComplianceController@download')->name('people.compliance.download');

    Route::get('/people/Calendar', 'People\Compliances\ComplianceController@Calendar')->name('people.compliance.Calendar');

    // Curd route for Facility Tour Categories Controller name FacilityTourCategoryController
    Route::get('people/onboarding/facility-tour-categories', 'People\Onboarding\FacilityTourCategoryController@index')->name('people.onboarding.facility-tour-categories.index');
    Route::post('people/onboarding/facility-tour-categories/store', 'People\Onboarding\FacilityTourCategoryController@store')->name('people.onboarding.facility-tour-categories.store');
    Route::get('people/onboarding/facility-tour-categories/view/{id}', 'People\Onboarding\FacilityTourCategoryController@show')->name('people.onboarding.facility-tour-categories.show');
    Route::post('people/onboarding/facility-tour-categories/update/{id?}', 'People\Onboarding\FacilityTourCategoryController@update')->name('people.onboarding.facility-tour-categories.update');
    Route::delete('people/onboarding/facility-tour-categories/destroy/{id}', 'People\Onboarding\FacilityTourCategoryController@destroy')->name('people.onboarding.facility-tour-categories.destroy');
    Route::post('people/onboarding/facility-tour-categories/image-update', 'People\Onboarding\FacilityTourCategoryController@imageUpdate')->name('people.onboarding.facility-tour-categories.image-update');
    Route::delete('people/onboarding/facility-tour-categories/image-delete', 'People\Onboarding\FacilityTourCategoryController@imageDelete')->name('people.onboarding.facility-tour-categories.image-delete');


    Route::get('resort/menu', 'MasterDashboardController@getMenuData')->name('resort.getMenuData');

    Route::get('resort/search','MasterSearchController@index')->name('resort.search.index');
      Route::get('workforce-planning/dashboard/ai-insights', 'WorkforcePlanningDashboardController@getAiInsights')->name('resort.workforceplan.dashboard.ai-insights');


      Route::get('people/approvel','People\ApprovalController@getApprovedRequests')->name('people.approvel.index');

      // Chat Module (web) — same controllers as the mobile 'api'-guard
      // routes in routes/api.php; both constructors resolve $this->resort
      // from either guard, so this is one conversation, reachable from
      // either platform, not a parallel web-only chat system.
      Route::get('chat/list', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'index'])->name('resort.chat.list');
      Route::get('chat/start-new', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'newChat'])->name('resort.chat.newChat');
      Route::get('chat/group-candidates', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'groupMemberCandidates'])->name('resort.chat.groupCandidates');
      Route::post('chat/create-group', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'createGroupChat'])->name('resort.chat.createGroup');
      Route::get('chat/group/{type_id}/new-member-list', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'newEmployeeList'])->name('resort.chat.newEmployeeList');
      Route::post('chat/group/{type_id}/add-member', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'addMember'])->name('resort.chat.addMember');
      Route::post('chat/group/{type_id}/remove-member', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'removeMember'])->name('resort.chat.removeMember');
      Route::post('chat/group/{type_id}/update', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'updateGroup'])->name('resort.chat.updateGroup');
      Route::post('chat/group/{type_id}/delete', [\App\Http\Controllers\API\ChatBoat\ChatController::class, 'deleteGroup'])->name('resort.chat.deleteGroup');
      Route::get('chat/view/{type}/{type_id}', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'chatView'])->name('resort.chat.view');
      Route::post('chat/send', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'sendMessage'])->name('resort.chat.send');
      Route::post('chat/mark-read', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'markAsRead'])->name('resort.chat.markRead');
      Route::post('chat/typing', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'typing'])->name('resort.chat.typing');
      Route::post('chat/read', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'markThreadRead'])->name('resort.chat.threadRead');
      Route::post('chat/delivered', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'markDelivered'])->name('resort.chat.delivered');
      Route::get('chat/message-status/{message_id}', [\App\Http\Controllers\API\ChatBoat\ConversationController::class, 'messageStatus'])->name('resort.chat.messageStatus');

      // Clinic — temporary (third-party/agency) doctor accounts. HR-only
      // (Common::hasFullDataAccess(), checked in the controller); mobile
      // login for these accounts is a separate guard, see routes/api.php.
      Route::get('clinic/temporary-doctors', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'index'])->name('resort.clinic.temporary-doctors.index');
      Route::post('clinic/temporary-doctors', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'store'])->name('resort.clinic.temporary-doctors.store');
      Route::post('clinic/temporary-doctors/{id}/update', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'update'])->name('resort.clinic.temporary-doctors.update');
      Route::post('clinic/temporary-doctors/{id}/reset-password', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'resetPassword'])->name('resort.clinic.temporary-doctors.resetPassword');
      Route::post('clinic/temporary-doctors/{id}/revoke-sessions', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'revokeSessions'])->name('resort.clinic.temporary-doctors.revokeSessions');
      Route::post('clinic/temporary-doctors/{id}/toggle-status', [\App\Http\Controllers\Resorts\Clinic\TemporaryDoctorController::class, 'toggleStatus'])->name('resort.clinic.temporary-doctors.toggleStatus');

  });
