<?php

/**
 * X-01: extends the Permission module's coverage to routes that aren't a
 * `module_pages` row themselves (background/AJAX endpoints a page's UI
 * calls — list-data, save, delete, download — rather than the page load
 * itself). Common::checkRouteWisePermission() checks this map only after
 * module_pages has no entry for the route.
 *
 * Format: 'route.name' => ['owner_page_internal_route', 'required_tick']
 *   - owner_page_internal_route: a module_pages.internal_route this route's
 *     access should follow (usually the parent page's route name).
 *   - required_tick: 'view' | 'create' | 'edit' | 'delete' — which
 *     Permissions-screen tick gates this specific route. GET/list/download
 *     endpoints are normally 'view'; store/update 'edit' or 'create';
 *     destroy 'delete'.
 *   - ['*', 'any_authenticated'] — every logged-in portal user may call it
 *     (own-profile/notification/global-search style routes; use sparingly).
 *
 * A route present in neither module_pages nor this map is currently
 * report-only: Common::checkRouteWisePermission() logs it
 * (Log::warning('UNMAPPED_ROUTE', ...)) and still allows it — unchanged
 * behavior, so adding this file breaks nothing on its own. Flip
 * 'enforce_unmapped' below to true only after the report-only log has run
 * against real traffic long enough to add every legitimate gap here first
 * (see the recommended rollout in SECURITY_AUDIT_REMAINING.md's X-01 entry
 * — a sudden switch to deny-by-default is an outage risk, not a quick flag
 * flip).
 *
 * This is a starting set (the routes named in this session's own fixes,
 * where an in-method role check already exists — this map is the outer
 * lock, that check is the inner one, per the audit's own two-layer model).
 * The other portal routes are covered by route_permissions_generated.php
 * (`php artisan routes:generate-permission-map --write`, inferred owner page
 * + tick; re-run when routes change); route_permissions_unmapped.php lists
 * the few it could not place. `php artisan routes:permission-report`
 * simulates what enforce_unmapped=true would deny per position.
 */

return [

    'enforce_unmapped' => false,

    // Generated entries (php artisan routes:generate-permission-map --write) first; the hand-written
    // entries below override them. config/route_permissions_unmapped.php lists the portal routes the
    // generator could not place — they stay unmapped (UNMAPPED_ROUTE) until given an owner page.
    'map' => array_merge(require __DIR__ . '/route_permissions_generated.php', [

        // Audit run-5 ROOT: the routes the generator couldn't place, given their owner page by hand so the map is complete.
        // Manning (org structure) screen — under Settings, like Resort Permissions.
        'resort.manning.index'           => ['resort.sitesettings', 'view'],
        'manning.dropdown.data'          => ['resort.sitesettings', 'view'],
        // CR 9 made resort.manning.index a People menu page; this Workforce Planning request must keep following Workforce Planning.
        'resort.manning.notification'    => ['resort.workforceplan.dashboard', 'edit'],
        'leave.travel-check'             => ['leave.apply', 'create'], // CR 2: pre-submit travel document check
        'resort.visa.WalletLedger.confirmDeposit' => ['resort.visa.DepositRequest', 'edit'], // CR 3: deposit payment confirmed
        'people.onboarding.verifyCredentials' => ['people.onboarding.index', 'edit'], // CR 4: HR manager Verify & Confirm (controller re-checks isHrManager)
        // Wave C applied AI (AppliedAiController also checks the module + its own role gate)
        'resort.visa.ai.xpatFilter'      => ['resort.visa.xpactEmployee', 'view'],
        'resort.visa.ai.readReceipt'     => ['resort.visa.xpactEmployee', 'edit'],
        'resort.visa.ai.receiptConfirm'  => ['resort.visa.xpactEmployee', 'edit'],
        'FileManage.aiSort.upload'       => ['Categories.Documents', 'create'],
        'FileManage.aiSort.status'       => ['Categories.Documents', 'view'],
        'FileManage.aiSort.file'         => ['Categories.Documents', 'create'],
        'FileManage.aiSort.discard'      => ['Categories.Documents', 'create'],
        'leave.ai.readTicket'            => ['leave.request', 'edit'],
        'leave.ai.applyTicket'           => ['leave.request', 'edit'],
        'leave.ai.seasonal'              => ['leave.dashboard', 'view'],
        // Group cost sharing (client CR Part 2): Payroll Configuration page; CostSplitController also gates (payroll.access, writes isHR).
        'payroll.cost-split.index'       => ['payroll.configration', 'view'],
        'payroll.cost-split.save'        => ['payroll.configration', 'edit'],
        'payroll.cost-split.destroy'     => ['payroll.configration', 'edit'],
        'manning.rank-grade-mapping'     => ['resort.sitesettings', 'view'],
        'manning.departments.data'   => ['resort.sitesettings', 'view'],
        'manning.departments.store'  => ['resort.sitesettings', 'create'],
        'manning.departments.inlineUpdate' => ['resort.sitesettings', 'edit'],
        'manning.divisions.data'     => ['resort.sitesettings', 'view'],
        'manning.divisions.store'    => ['resort.sitesettings', 'create'],
        'manning.divisions.inlineUpdate' => ['resort.sitesettings', 'edit'],
        'manning.sections.data'      => ['resort.sitesettings', 'view'],
        'manning.sections.store'     => ['resort.sitesettings', 'create'],
        'manning.sections.inlineUpdate' => ['resort.sitesettings', 'edit'],
        'manning.positions.data'     => ['resort.sitesettings', 'view'],
        'manning.positions.store'    => ['resort.sitesettings', 'create'],
        'manning.positions.inlineUpdate' => ['resort.sitesettings', 'edit'],
        'manning.departments.destroy' => ['resort.sitesettings', 'delete'],
        'manning.divisons.destroy' => ['resort.sitesettings', 'delete'],
        'manning.positions.destroy' => ['resort.sitesettings', 'delete'],
        'manning.sections.destroy' => ['resort.sitesettings', 'delete'],
        'resort.testPushNotification'    => ['resort.sitesettings', 'edit'],
        // Manning requests (HOD workforce dashboard) — the Workforce Planning "Manning" page.
        'manning.responses.categoriesWithData'     => ['resort.budget.manning', 'view'],
        'manning.responses.getDraft'               => ['resort.budget.manning', 'view'],
        'manning.responses.getPositionsByCategory' => ['resort.budget.manning', 'view'],
        'manning.responses.closeNotification'      => ['resort.budget.manning', 'view'],
        'manning.responses.saveDraft'              => ['resort.budget.manning', 'create'],
        'manning.responses.store'                  => ['resort.budget.manning', 'create'],
        'manning.fetch.employees'                  => ['resort.budget.manning', 'view'],
        'manning.fetch.currentYearData'            => ['resort.budget.manning', 'view'],
        // Workforce dashboard data and occupancy (forecast input lives with the budget configuration).
        'resort.department.wise.budget.data' => ['resort.workforceplan.dashboard', 'view'],
        'employee.nationality.data'          => ['resort.workforceplan.dashboard', 'view'],
        'occupancy.getData'                  => ['resort.workforceplan.dashboard', 'view'],
        'resort.occupancy.store'             => ['resort.budget.config', 'edit'],
        'resort.occupancy.ImportDatas'       => ['resort.budget.config', 'edit'],
        'resort.bulk-occupancy.store'        => ['resort.budget.config', 'edit'],
        // Salary increment (gated in-method too — canSeeIncrements, run-5 U4).
        'employee.salaryincrement.get'       => ['people.salary-increment.index', 'view'],
        'employee.salaryincrement.save'      => ['people.salary-increment.index', 'edit'],
        'employee.bulksalaryincrement.save'  => ['people.salary-increment.index', 'edit'],
        // Issue panel reminder history on People › Compliance (read-only).
        'people.compliance.reminders'        => ['people.compliance.index', 'view'],
        // Employee add / import / export — Master Import.
        'resort.Add.Employee'                        => ['resort.masterimport.index', 'view'],
        'resort.Depat_Position_Emp_Import'           => ['resort.masterimport.index', 'create'],
        'resort.export.Employee'                     => ['resort.masterimport.index', 'view'],
        'resort.import.status'                       => ['resort.masterimport.index', 'view'],
        'resort.employee.importCasualIntern'         => ['resort.masterimport.index', 'view'],
        'resort.employee.downloadCasualInternTemplate' => ['resort.masterimport.index', 'view'],
        'resort.employee.uploadCasualIntern'         => ['resort.masterimport.index', 'create'],
        // Lookups every portal user needs; each is resort-scoped in the controller (employee list also department-scoped).
        'resort.employeelist'        => ['*', 'any_authenticated'],
        // F6 My Tasks: own tasks only, scoped in TaskController / TaskService::canSee.
        'resort.tasks.index'         => ['*', 'any_authenticated'],
        'resort.tasks.store'         => ['*', 'any_authenticated'],   // TaskService::assignableQuery decides the assignee
        'resort.tasks.complete'      => ['*', 'any_authenticated'],
        'resort.tasks.comment'       => ['*', 'any_authenticated'],
        'resort.tasks.status'        => ['*', 'any_authenticated'],
        // Wave B self-service pages: data scoped in the controllers (own rows / HR sees all / dept scope).
        'resort.calendar.index'      => ['*', 'any_authenticated'],
        'resort.calendar.events'     => ['*', 'any_authenticated'],
        'resort.calendar.rsvp'       => ['*', 'any_authenticated'],   // EventRsvp: invitees only
        'resort.hr_tickets.index'    => ['*', 'any_authenticated'],
        'resort.hr_tickets.store'    => ['*', 'any_authenticated'],
        'resort.hr_tickets.reply'    => ['*', 'any_authenticated'],   // HrTickets::visibleTo
        'resort.hr_tickets.resolve'  => ['*', 'any_authenticated'],
        'resort.hr_tickets.triage'   => ['*', 'any_authenticated'],   // Common::isHR() in the controller
        'leave.travel_requests.index'    => ['*', 'any_authenticated'],
        'leave.travel_requests.store'    => ['*', 'any_authenticated'],
        'leave.travel_requests.employee' => ['*', 'any_authenticated'],   // HR or the employee themself
        'leave.travel_requests.decide'   => ['*', 'any_authenticated'],   // Common::isHR() in the controller
        // Scheduled reports: ReportScheduleController gates on resort.report.index View and own schedules.
        'resort.report.schedules.index'    => ['resort.report.index', 'view'],
        'resort.report.schedules.store'    => ['resort.report.index', 'view'],
        'resort.report.schedules.toggle'   => ['resort.report.index', 'view'],
        'resort.report.schedules.run'      => ['resort.report.index', 'view'],
        'resort.report.schedules.destroy'  => ['resort.report.index', 'view'],
        'resort.report.schedules.download' => ['resort.report.index', 'view'],
        'reports.update'                   => ['resort.report.index', 'edit'],   // Reports QA M2: edit saves the same report
        // Server-served file download: FileAccess decides per file, same page as viewing a file.
        'FileManage.download'        => ['Employees.Documents', 'view'],
        // F8 e-signature Accept: own employee only, documents resolved resort-scoped server-side (AcknowledgementService).
        'resort.acknowledgements.store' => ['*', 'any_authenticated'],
        'resort.acknowledgements.index' => ['*', 'any_authenticated'],
        'resort.acknowledgements.file'  => ['*', 'any_authenticated'],
        'resort.get.ResortDivision'  => ['*', 'any_authenticated'],
        'resort.get.position'        => ['*', 'any_authenticated'],
        'resort.airports.search'     => ['*', 'any_authenticated'],
        // Verify-3 L13: shared lookups whose generated owner most callers do not hold. Each is resort-scoped in its
        // controller; the inner gates stay: PositionSections = sections/positions only (ConfigController lets it past
        // its HR gate); the TA agent routes keep ConfigController's HR/GM gate (Leave config and TA config share them);
        // getReportingPerson returns picker fields only and, for a non-HR/non-Visa user, their own department only;
        // getBenefitGridByPosition = entitlement flags of a grade, no amounts; employee.get.details keeps the
        // payroll.access middleware (HR/Finance) since it returns settlement and pay data.
        'resort.ta.PositionSections'        => ['*', 'any_authenticated'],
        'resort.ta.getResortAgentTicketList' => ['*', 'any_authenticated'],
        'resort.ta.add.Agent'               => ['*', 'any_authenticated'],
        'resort.ta.inlineUpdateAgent'       => ['*', 'any_authenticated'],
        'resort.ta.destroyAgentList'        => ['*', 'any_authenticated'],
        'people.getDepartmentsByDivision'   => ['*', 'any_authenticated'],
        'people.getSectionByDepartment'     => ['*', 'any_authenticated'],
        'people.getPositionBySection'       => ['*', 'any_authenticated'],
        'people.getReportingPerson'         => ['*', 'any_authenticated'],
        'people.getBenefitGridByPosition'   => ['*', 'any_authenticated'],
        'employee.get.details'              => ['*', 'any_authenticated'],
        // Every page's header converts currency with it; reads only the caller's own resort's rate (route param ignored).
        'getCurrencyRates'                  => ['*', 'any_authenticated'],

        // Second routes renamed so route:cache works (each follows the page its old shared name did).
        'GrievanceAndDisciplinery.grivance.DestroyGrivance'   => ['GrievanceAndDisciplinery.grivance.GrivanceIndex', 'delete'],

        // Resort Permissions screen — follows the Settings page (UpdateInternalPermissions already requires its edit tick).
        'resort.Page.Permission'              => ['resort.sitesettings', 'view'],
        'resorts.searchPermissions'           => ['resort.sitesettings', 'view'],
        'resort.get.InternalPermissiones'     => ['resort.sitesettings', 'view'],
        'resorts.update_internal_permissions' => ['resort.sitesettings', 'edit'],

        // Talent Acquisition — applicant document access / destructive actions
        // (ApplicantsController, gated in-method via requireHrAccess() — T-05)
        'resort.ta.DownloadFile'            => ['resort.vacancies.FreshApplicant', 'view'],
        'resort.ta.DownloadAllFiles'        => ['resort.vacancies.FreshApplicant', 'view'],
        'resort.ta.DownloadAllFilesZip'     => ['resort.vacancies.FreshApplicant', 'view'],
        'resort.ta.destoryApplicant'        => ['resort.vacancies.FreshApplicant', 'delete'],
        'resort.ta.deleteTalentPoolApplicant' => ['resort.ta.TalentPool', 'delete'],
        'resort.ta.sendOfferLetter'         => ['resort.vacancies.FreshApplicant', 'edit'],
        'resort.ta.sendContract'            => ['resort.vacancies.FreshApplicant', 'edit'],
        'resort.ta.saveSalaryAllocation'    => ['resort.vacancies.FreshApplicant', 'edit'],
        'interview-assessment.update'       => ['interview-assessment.index', 'edit'],

        // Performance — KPI approval, PIP/PDP, cycle delete, review export
        // (gated in-method — PF-02/PF-03/PF-04/PF-05). KPI/PIP/PDP don't
        // have their own module_pages row at all (only Hrdashboard/
        // Meeting.index/cycle/configuration/MonltyCheckIn are registered
        // for this module) — pointed at the closest real registered page
        // (Performance.cycle) rather than a page name that doesn't exist;
        // give KPI/PIP/PDP their own module_pages rows as a follow-up.
        'Performance.config.ReviewTypes.inlineUpdate' => ['Performance.configuration', 'edit'],
        'Performance.kpi.approve'    => ['Performance.cycle', 'edit'],
        'Performance.kpi.reject'     => ['Performance.cycle', 'edit'],
        'Performance.pip.store'      => ['Performance.cycle', 'create'],
        'Performance.pip.archive'    => ['Performance.cycle', 'delete'],
        'Performance.pip.restore'    => ['Performance.cycle', 'edit'],
        'Performance.pdp.store'      => ['Performance.cycle', 'create'],
        'Performance.pdp.archive'    => ['Performance.cycle', 'delete'],
        'Performance.pdp.restore'    => ['Performance.cycle', 'edit'],
        'Performance.cycle.destory'  => ['Performance.cycle', 'delete'],
        'Performance.Review.gmExport' => ['Performance.cycle', 'view'],

        // SOS — destructive/broad actions (gated in-method — SO-02)
        'sos.emergency.destroy'        => ['sos.dashboard.index', 'delete'],
        'sos.emergency.update.status'  => ['sos.dashboard.index', 'edit'],
        'sos.updateMassInstruction'    => ['sos.dashboard.index', 'edit'],
        'sos.config.SOSApproversStore' => ['sos.config.index', 'create'], // SOS audit C2: named approvers

        // Leader master dashboard widgets: data is scoped in LeaderDashboard; decisions go
        // through the Leave / T&A endpoints' own approver checks.
        'resort.master.leader_roster'  => ['*', 'any_authenticated'],
        'resort.master.leader_request' => ['*', 'any_authenticated'],

        // File sharing lives on the Employees Documents screen (the generated owner FileManage.Permission is a hidden,
        // Inactive page). FileShareController::ownsShareable() still checks the item itself.
        'FileShare.index'       => ['Employees.Documents', 'view'],
        'FileShare.received'    => ['Employees.Documents', 'view'],
        'FileShare.employees'   => ['Employees.Documents', 'view'],
        'FileShare.departments' => ['Employees.Documents', 'view'],
        'FileShare.store'       => ['Employees.Documents', 'create'],
        'FileShare.destroy'     => ['Employees.Documents', 'delete'],

        // Employee picker shared by Performance meetings and the Survey create screen; the method itself is resort- and
        // department-scoped (Common::getScopedDepartmentIds) and returns only picker fields.
        'Performance.Meeting.GetPerformanceEmp' => ['*', 'any_authenticated'],

        // NPC pay scales (client CR item 8) follow Payroll Configuration; PayScaleController keeps payroll.access inside.
        'payroll.pay-scales.index'            => ['payroll.configration', 'view'],
        'payroll.pay-scales.save-scale'       => ['payroll.configration', 'edit'],
        'payroll.pay-scales.save-step'        => ['payroll.configration', 'edit'],
        'payroll.pay-scales.save-allowance'   => ['payroll.configration', 'edit'],
        'payroll.pay-scales.delete-step'      => ['payroll.configration', 'delete'],
        'payroll.pay-scales.delete-allowance' => ['payroll.configration', 'delete'],
        'payroll.pay-scales.assign'           => ['payroll.configration', 'edit'],

        // Incidents QA 18-M6: HR closes an approved case (controller also checks isIncidentHR).
        'incident.resolve'                    => ['incident.index', 'edit'],

    ]),

];
