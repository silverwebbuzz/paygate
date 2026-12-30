<?php

namespace App\Domain\Qa;

use App\Support\Hosts;

/**
 * The QA checklist shown in Admin › QA Checklist (super admins, every environment):
 * every feature built so far, where it is, how to test it by hand, who to
 * log in as, and which automated tests cover it (`tests`: "ClassTest" for a
 * whole test class or "ClassTest::test_name" for one test; the Re-run
 * button runs exactly these).
 *
 * Keep it up to date: when a phase adds a screen or a rule, add a row here
 * in the same commit. Keys are stable ids: results are stored against them.
 */
final class Checklist
{
    /**
     * Who to log in as. The demo usernames exist only on a local machine
     * (LocalDemoUserSeeder, password "password"); on staging, use a user
     * with the same role.
     *
     * @var array<string, array{label: string, username: string|null}>
     */
    public const LOGINS = [
        'admin' => ['label' => 'Super admin', 'username' => 'admin'],
        'ops' => ['label' => 'Admin · Operations', 'username' => 'ops'],
        'finance' => ['label' => 'Admin · Finance', 'username' => 'finance'],
        'partner' => ['label' => 'Partner owner', 'username' => 'partner'],
        'developer' => ['label' => 'Partner developer', 'username' => 'developer'],
        'branch' => ['label' => 'Branch owner', 'username' => 'branch'],
        'operator' => ['label' => 'Branch operator', 'username' => 'operator'],
        'guest' => ['label' => 'Not signed in', 'username' => null],
        'customer' => ['label' => 'Customer (payment link, no login)', 'username' => null],
        'api' => ['label' => 'Partner API key (signed call)', 'username' => null],
        'system' => ['label' => 'Nobody: automated only', 'username' => null],
    ];

    /**
     * @return list<array{key: string, title: string, items: list<array{key: string, name: string, url: string|null, description: string, steps: list<string>, login: list<string>, tests: list<string>}>}>
     */
    public static function sections(): array
    {
        return [
            self::section('access', 'Sign-in & security', [
                self::item('access.login', 'Login', '/login',
                    'One login page for everyone; each user lands in their own portal (/admin, /partner, /branch).',
                    ['Log in as each demo user and check you land in the right portal.', 'Enter a wrong password: an error shows and the attempt appears in Audit Logs › Security.', 'Try 6 wrong passwords quickly: you are asked to wait (rate limit).', 'Sign out from the sidebar.'],
                    ['admin', 'partner', 'branch'],
                    ['AuthenticationTest', 'DashboardTest']),
                self::item('access.two_factor', 'Two-factor authentication', '/two-factor-setup',
                    'Where 2FA is on (live), every user, partners included, must set up an authenticator app before using their portal. After login they get a separate page without the menu: install app, scan QR code, enter code, save recovery codes, then the dashboard. The password isn’t asked again after a fresh login (client request 2026-12-01).',
                    ['Log in as an admin, branch and partner user without 2FA: the setup page opens, with no menu and no password form.', 'Install the app, scan the QR code, enter a wrong code (error), then the right one.', 'Tick “I have saved these codes” and go on: the dashboard opens.', 'Sign out and in again: the 6-digit code is asked, not the setup page.', 'Reload halfway through setup: start again with the same QR code.'],
                    ['admin', 'branch', 'partner'],
                    ['TwoFactorEnforcementTest', 'TwoFactorChallengeTest']),
                self::item('access.password_reset', 'Forgot password', '/admin/users',
                    'There is no e-mail in the system, so there is no reset link: an admin (or the branch / partner owner for their own users) sets a new password from the Users screen.',
                    ['Open /forgot-password: not found.', 'As admin@, open Users and use "Set password" on a user.', 'Log in as that user with the new password; the old one is refused.'],
                    ['guest', 'admin'],
                    ['UserManagementTest', 'PasswordConfirmationTest']),
                self::item('access.portals', 'Portal separation', '/admin',
                    'Each user only reaches their own portal; each domain (portal, API, payment page) only answers its own pages.',
                    ['Log in as branch@ and open /admin and /partner: both are refused (403).', 'Check Audit Logs › Security as admin: the refusal is recorded.', 'Open http://api.paygate.local/login: not found.', 'Open /horizon as ops@ (no Horizon permission): refused; as admin@: opens.'],
                    ['branch', 'admin'],
                    ['PortalAccessTest', 'HostIsolationTest']),
                self::item('access.hardening', 'Security headers & hardening', '/login',
                    'Every response carries browser security headers; failed API logins are locked out per IP; private files need 2FA; webhooks can’t be redirected into the server’s network. Server settings are checked by paygate:security-check (Document/Security-Testing.md).',
                    ['Open /login, then browser DevTools › Network › the page › Headers: X-Frame-Options SAMEORIGIN, X-Content-Type-Options nosniff, Referrer-Policy and Content-Security-Policy are present.', 'Run php artisan paygate:security-check on the server: no FAIL (locally FAILs are expected).', 'Run scripts/security-scan.sh against staging from your Mac: no FAIL.'],
                    ['admin'],
                    ['HardeningTest']),
                self::item('access.security_report', 'Security Report', '/admin/security-report',
                    'Super admins build the client’s security & performance report: automated scan run by the server, manual tests, findings, decisions; HTML preview and PDF.',
                    ['As admin@, open Testing › Security Report and fill in Report details.', 'Press Run scan: the scan finishes within a couple of minutes (Horizon running) and the results appear under Automated scan.', 'Mark a manual test Pass with a note and set a finding to Verified.', 'Open Preview & PDF: the note and statuses are in the report; Download PDF gives the same document.', 'Log in as ops@: the menu item is missing and the address is refused.'],
                    ['admin'],
                    ['SecurityReportTest']),
                self::item('access.suspended', 'Suspended users', '/admin/users',
                    'A suspended user can’t log in, and is logged out at the next click if suspended while working.',
                    ['As admin, suspend a test user (with a reason).', 'In another browser that user is signed out at their next click and can’t log in again.', 'Reactivate the user: login works again.'],
                    ['admin'],
                    ['SuspendedUserTest']),
                self::item('access.profile', 'Profile, password & appearance', '/settings/profile',
                    'Everyone can change their name, password and appearance (light / dark); the username is changed only by an admin.',
                    ['Change your name and save: it shows in the sidebar.', 'Change your password under Security (asks the current one).', 'Switch Appearance to dark and back.', 'The username field can’t be edited, and there is no e-mail field.'],
                    ['admin', 'partner', 'branch'],
                    ['ProfileUpdateTest', 'SecurityTest']),
                self::item('access.audit_trail', 'Logs can’t be changed', null,
                    'Audit and security logs are append-only in the database: nobody can edit or delete them, and users with history can’t be deleted.',
                    ['Nothing to click: covered by the automated tests.'],
                    ['system'],
                    ['SecurityLogTest']),
                self::item('access.create_admin', 'First super admin (server command)', null,
                    'On a new server the first super admin is created with `php artisan paygate:create-admin`; it is audited.',
                    ['On staging only, when setting up: run the command and log in with the new account.'],
                    ['system'],
                    ['CreateAdminCommandTest']),
            ]),

            self::section('users', 'Roles & users', [
                self::item('users.roles', 'Roles & Permissions', '/admin/roles',
                    'Roles per portal with a menu × View / Insert / Update / Delete grid. The super admin role is locked and always holds everything. Admin roles also choose which reports they can open, in New role and in the grid; the menu, direct links, exports and earlier export files follow it (client request 2026-12-01).',
                    ['Open Roles, pick the Admin tab, click "New role", tick two reports and create it: only those two are ticked in the grid. Tick a few more permissions and save.', 'Log in as a user with that role: the Reports menu has only those two; another report’s link is refused.', 'In the grid, untick Reports › View: every report clears; tick it: all are ticked.', 'Edit it: the change appears in Audit Logs with before → after.', 'Try to open the Super admin role: it is locked.', 'Delete your new role (only unused custom roles can be deleted).'],
                    ['admin'],
                    ['RoleManagementTest', 'RolePermissionTest', 'ReportingTest::test_an_admin_role_opens_and_exports_only_its_chosen_reports', 'ReportingTest::test_every_admin_report_has_its_own_permission_and_existing_roles_keep_them_all']),
                self::item('users.admin_users', 'Users (Admin)', '/admin/users',
                    'All users of all portals (Active / Inactive). "Add admin user" adds admin users only; set a new password, change role or username, deactivate, reset 2FA. The Admin role does everything except the super-admin tools and can’t manage super admins.',
                    ['Add an admin user with a password; log in as them in a private window.', 'The role list only offers admin roles.', 'Set password on a user: the old one stops working.', 'Change a user’s role: recorded in Audit Logs.', 'Deactivate with a reason, then activate.', 'Reset 2FA of a user: they must set it up again.', 'You can’t deactivate yourself or the last super admin.', 'As an Admin-role user: Testing and Developer are not in the menu, and Super admin is not in the role list.'],
                    ['admin'],
                    ['UserManagementTest']),
                self::item('users.organisation_users', 'Users of a partner / branch (Admin)', '/admin/partners',
                    'Each partner’s and branch’s users are added and managed from its own Users page.',
                    ['On Partners, click "Users" on a partner row (or in its drawer).', 'Only that partner’s users are listed; "Add user" offers partner roles only.', 'Add a developer with a password and log in as them.', 'Do the same from Branches.'],
                    ['admin'],
                    ['UserManagementTest::test_a_partner_users_page_lists_and_adds_only_that_partners_users', 'UserManagementTest::test_admin_adds_a_branch_user_on_the_branch_users_page_who_can_log_in_at_once']),
                self::item('users.owner_users', 'Users (partner / branch owners)', '/branch/users',
                    'Partner and branch owners manage the users of their own organisation only.',
                    ['As branch@, add an operator with a password: the organisation is fixed to your branch.', 'Only your branch’s users are listed.', 'Do the same as partner@ on /partner/users.', 'As operator@, Users is not in the menu.'],
                    ['branch', 'partner', 'operator'],
                    ['UserManagementTest::test_owners_add_users_to_their_own_organisation_only', 'UserManagementTest::test_owners_cannot_manage_users_of_another_organisation', 'UserManagementTest::test_admin_sees_all_users_and_owners_only_their_own_organisation']),
            ]),

            self::section('partners', 'Partners', [
                self::item('partners.list', 'Partner list & drawer', '/admin/partners',
                    'All partners with status; click a row for the drawer (keys, rates, branches, activity).',
                    ['Open Partners and click a partner: the drawer shows API keys, rates, mapped branches and activity.', 'Branches tab › Routing check: enter an amount and press Check. Every account at a mapped branch says Yes or why a deposit can’t go to it; every mapped branch says Yes or why a payout can’t; and how many deposits / withdrawals each branch got today (client report 2026-11-29: only one branch gets payments).', 'Search by code or name.', 'Under the API key, Download partner file appears once the key, return URL, pay-in callback URL and pay-in webhook URL are set, plus the payout webhook URL when pay-out is on. The PDF does not contain the secret.', 'Click Enabled or Disabled on Pay-in or Pay-out: a dialog asks for a reason, then the list updates. The activity and Audit Logs show who did it.', 'Click "Edit limits" on a row: only the deposit and withdrawal limits (minimum, maximum, daily) can be changed. -1 means unlimited. Name, rates and other settings stay as they are.', 'As branch@ or partner@, /admin/partners is refused.'],
                    ['admin'],
                    ['PartnerManagementTest::test_partner_list_and_wizard_open_for_admins', 'PartnerManagementTest::test_the_drawer_detail_loads_on_demand', 'PayoutTest::test_the_partner_routing_check_says_why_a_branch_gets_nothing', 'PartnerManagementTest::test_partners_and_branches_cannot_open_partner_management', 'PartnerManagementTest::test_payin_and_payout_toggles_from_the_list_are_audited', 'PartnerManagementTest::test_limits_from_the_list_change_only_deposit_and_withdrawal_limits']),
                self::item('partners.wizard', 'New partner wizard (7 steps)', '/admin/partners/create',
                    'Profile, API & security (allowed IPs), payment configuration, commission, withdrawal, branch mapping, review. The API key is shown once.',
                    ['Click "New partner": “Payment page expires after” starts at 5 minutes (client request 2026-12-01).', 'Fill each step; leave a required field empty to see the error on that step.', 'Enter 0.0.0.0/0 as allowed IP: refused.', 'Finish with "Create & activate": the key and secret show once; copy them.', 'Reload: the secret is never shown again.'],
                    ['admin'],
                    ['PartnerManagementTest::test_the_wizard_creates_a_draft_partner_with_everything_and_a_key_shown_once', 'PartnerManagementTest::test_invalid_input_is_rejected_per_field', 'PartnerManagementTest::test_whole_internet_ranges_are_refused', 'PartnerManagementTest::test_create_and_activate_goes_live_in_one_step_or_not_at_all', 'PartnerRulesTest']),
                self::item('partners.edit', 'Edit partner & commission rates', '/admin/partners/{id}/edit',
                    'Changes apply from now; old rates are kept as history. A rate below a mapped branch’s rate is allowed but flagged (platform would lose money).',
                    ['Edit a partner and change the deposit rate: the drawer shows the old rate with an end date.', 'Set it below a mapped branch’s rate: a warning shows before saving.', 'For a live partner, the code can’t be changed.', 'As finance@ (no partner update), the edit is refused.'],
                    ['admin', 'finance'],
                    ['PartnerManagementTest::test_editing_changes_rates_from_now_and_keeps_history', 'PartnerManagementTest::test_a_rate_below_a_mapped_branch_is_allowed_but_flagged', 'PartnerManagementTest::test_code_is_fixed_once_the_partner_is_live', 'PartnerManagementTest::test_admins_without_partner_update_permission_cannot_edit']),
                self::item('partners.status', 'Partner status', '/admin/partners',
                    'Draft → active → suspended / offboarded, always with a reason; unmapping a branch deactivates the pair instead of deleting it.',
                    ['Suspend an active partner with a reason: its API calls are refused.', 'Reactivate it.', 'Remove a branch in the partner’s mapping step: the pair shows as inactive.'],
                    ['admin'],
                    ['PartnerManagementTest::test_status_changes_follow_the_lifecycle_and_need_a_reason', 'PartnerManagementTest::test_unmapping_a_branch_deactivates_rather_than_deletes']),
                self::item('partners.keys_admin', 'API keys (Admin)', '/admin/partners',
                    'Generate (needs your password), rotate (old key keeps working for the overlap window) and revoke (password + reason) a partner’s keys.',
                    ['In the partner drawer, generate a key: your password is asked; the secret shows once, with Download partner file. That PDF contains the secret.', 'Download it again from the partner list: the secret is not in the file.', 'Generate another: the old one shows "Rotating out".', 'Revoke one with a reason: status Revoked, recorded in Audit Logs.'],
                    ['admin'],
                    ['ApiCredentialsTest::test_rotation_keeps_the_old_key_working_for_the_overlap_window', 'ApiCredentialsTest::test_generating_a_key_needs_the_persons_password', 'ApiCredentialsTest::test_rotating_a_key_is_audited', 'ApiCredentialsTest::test_revoking_needs_password_and_reason_and_is_audited', 'ApiCredentialsTest::test_a_key_of_another_partner_cannot_be_revoked_through_this_partner', 'PartnerIntegrationFileTest']),
                self::item('partners.offline', 'Offline partner: payment links (no website)', '/partner/payment-links',
                    'Client request 2026-12-02: a partner with no website. Admin sets Partner type = Offline. The partner makes a deposit or withdrawal link in Payments › Payment Links (customer name, mobile optional, amount), copies it and sends it to the customer. A deposit link is the normal payment page; a withdrawal link asks the customer for bank or UPI details and then goes to a branch’s Manual Payout queue. The link stays open “Link stays open for” minutes (default 15); once opened, the customer has the partner’s payment time (default 5). Each link works once; an unused link can be cancelled.',
                    ['As admin, New partner: choose Partner type “Offline (payment links)”. Step 2 says nothing is needed; set “Link stays open for” on step 3. Create & activate: no API key is shown, and the list shows an “Offline” tag.', 'Add a partner owner user and log in as them: the menu has Payments › Payment Links and no Developers menu. /partner/developers sends you to the dashboard.', 'Make a deposit link (₹500, name, no mobile): it appears on top with Copy link and in My links as “Not used yet”.', 'Open the link in a private window: the usual payment page with the partner’s name. The timer shows the payment time (5 min), not 15.', 'Pay as usual (choose UPI, send UTR and screenshot): the link shows “In progress”, then “Paid” after the branch approves.', 'Make another link and click Cancel: the customer page says the link was cancelled.', 'Make a link and don’t open it for the link time: it shows Expired.', 'Switch to the Withdrawal tab (only when pay-out is enabled for the partner): make a ₹900 link, open it, enter bank details (account number twice) or a UPI ID and send. The payout appears in the branch’s Manual Payout queue. Opening the link again shows “Details received”.', 'Turn withdrawals off on the partner’s branch mapping and make a withdrawal link: refused with “No branch is set up to pay a withdrawal of this amount… Contact the admin.” No link is made.', 'Log in as a website (online) partner: no Payment Links menu, and /partner/payment-links sends you to the dashboard.'],
                    ['admin', 'partner'],
                    ['OfflinePartnerTest']),
            ]),

            self::section('branches', 'Branches, mapping & accounts', [
                self::item('branches.list', 'Branch list & form', '/admin/branches',
                    'Branches with limits (daily reset or top-up allowance), commission rates, mapped partners and the branch admin, who is invited on save.',
                    ['Click "New branch", fill limits and rates, map a partner, add the branch admin’s username and password.', 'Save: the branch admin can log in at once.', 'Activate a branch without rates for an enabled direction: refused.', 'A branch rate above the partner’s rate is saved with a warning.', 'Click "Edit limits" on a row: only the deposit and withdrawal limits change. A top-up branch does not show the daily deposit limit. Name, rates and allowance stay as they are.'],
                    ['admin'],
                    ['BranchManagementTest::test_branch_list_and_form_open_for_admins_only', 'BranchManagementTest::test_creating_a_branch_saves_limits_rates_partners_and_its_admin', 'BranchManagementTest::test_activation_needs_rates_for_enabled_directions', 'BranchManagementTest::test_a_branch_rate_above_a_partner_rate_is_allowed_but_flagged', 'BranchManagementTest::test_limits_from_the_list_change_only_deposit_and_withdrawal_limits']),
                self::item('branches.topups', 'Deposit allowance top-ups', '/admin/branches',
                    'Branches on "Deposit limit · top-up" receive deposits up to an allowance that Admin tops up (history kept, never below zero).',
                    ['Open a top-up branch’s drawer › Top-ups, add ₹10,000 with a note: the allowance grows and the history row shows who did it.', 'Try to remove more than is left: refused.', 'A daily-reset branch has no top-up button.'],
                    ['admin'],
                    ['BranchManagementTest::test_topups_change_the_allowance_with_history_and_never_go_negative', 'BranchManagementTest::test_daily_limit_branches_cannot_be_topped_up']),
                self::item('branches.status', 'Branch status', '/admin/branches',
                    'Activate, pause and suspend branches following the lifecycle.',
                    ['Pause an active branch: its accounts get no new pay-ins.', 'Activate it again.'],
                    ['admin'],
                    ['BranchManagementTest::test_status_changes_follow_the_lifecycle']),
                self::item('branches.mapping', 'Branch mapping (partner ↔ branch)', '/admin/mappings',
                    'A partner can be ticked onto many branches, and a branch onto many partners. Pair rates, direction switches and pair limits are edited on Branch mapping; the margin is shown.',
                    ['Open Partner → branches, pick a partner and tick several branches, then save.', 'Untick one: that pair stops, its history stays.', 'Open Branch → partners and tick several partners for one branch.', 'On Branch mapping, set a pair rate: it overrides the default; remove it again.', 'Set rates that lose money: saved with a warning, recorded in Audit Logs.', 'As ops@ without commission rights, pair rates can’t be changed.'],
                    ['admin', 'ops'],
                    ['MappingTest']),
                self::item('branches.accounts_branch', 'Bank & UPI accounts (branch)', '/branch/accounts',
                    'The branch adds its bank accounts / UPI IDs with limits; they wait for Admin verification. The list uses the same layout as admin (limits, bank and UPI details, verification, status) without a branch column, and shows the full account number and UPI ID. After an account is verified, the branch can turn it off and back on. Changing the bank or UPI details sends it for verification again. Numbers are stored encrypted.',
                    ['As branch@, click "Add account", enter bank details and a UPI ID with limits.', 'It shows "Pending verification".', 'Add the same account number again (even from another branch): refused.', 'Limits above the branch limits are refused.', 'As operator@: you can see the list but not add.'],
                    ['branch', 'operator'],
                    ['PaymentAccountTest::test_a_branch_adds_an_account_stored_encrypted_and_waiting_for_verification', 'PaymentAccountTest::test_the_same_account_or_upi_id_cannot_be_registered_twice_even_by_another_branch', 'PaymentAccountTest::test_limits_must_sit_inside_the_branch_limits', 'PaymentAccountTest::test_operators_can_view_but_not_add_accounts', 'PaymentAccountTest::test_branches_only_see_and_change_their_own_accounts']),
                self::item('platform.deposit-cases', 'Deposit Cases (Admin)', '/admin/guide/deposit-cases',
                    'Guide › Deposit Cases (Super admin and Admin roles only; not Operations, Finance, Viewer or custom admin roles, never branches or partners): when a deposit is approved automatically, with a title and a flow chart for each of 20 cases, why automatic approval is not recommended when the account is different, 5 fraud risks with how to lower them, how to check who paid, the suggested fix and 5 questions. Download PDF saves a ready-made file (client request 2026-12-01).',
                    ['As admin@, click Guide › Deposit Cases: the flow charts show; click a title in “Find your case”: it goes to that case.', 'Click Download PDF: Deposit-Cases.pdf downloads without a print window; click Full screen: it opens in a new tab.', 'As ops@ and finance@: Guide has no Deposit Cases, and /admin/guide/deposit-cases (also /preview and /download) is refused.', 'As branch@ and partner@, open /admin/guide/deposit-cases: refused.'],
                    ['admin'],
                    ['GuideTest::test_main_admins_open_the_deposit_cases_and_download_the_pdf', 'GuideTest::test_nobody_else_gets_the_deposit_cases']),
                self::item('branches.guide', 'Branch Guide', '/branch/guide',
                    'Every branch user (Branch admin and Operator) has a Guide menu: how to use the branch portal step by step, with screenshots. Menus an Operator does not see are marked “Branch admin only”.',
                    ['As branch@, click Guide in the menu: sections from Log in to Quick answers, each with pictures.', 'Click a picture: it opens full size in a new tab.', 'Search “approve”: only the matching sections stay.', 'As operator@ the Guide opens too; admin-only sections are dimmed in the side list.'],
                    ['branch'],
                    ['GuideTest']),
                self::item('branches.accounts_admin', 'Account verification (Admin)', '/admin/accounts',
                    'Admin sees the full bank and UPI details. Verification is a dropdown: verified, pending or unverified. Status is a switch: active or inactive. An account can be switched on only after it is verified.',
                    ['As ops@, open Bank & UPI Accounts: each row shows the branch, limits, full account number, IFSC, UPI and a verification dropdown.', 'Set verification to Verified, then switch the account to Active: it receives customers.', 'Switch it back to Inactive, then set verification to Unverified: it cannot be switched on.', 'Click "Review" on a pending account and verify it.', 'Reject another one with a reason; the branch edits and resubmits.'],
                    ['ops', 'branch'],
                    ['PaymentAccountTest::test_admin_verifies_then_the_branch_activates_and_pauses', 'PaymentAccountTest::test_changing_payment_details_needs_verification_again_but_limits_do_not', 'PaymentAccountTest::test_rejection_needs_a_reason_and_editing_resubmits', 'PaymentAccountTest::test_lists_show_the_full_bank_and_upi_details_and_revealing_is_audited', 'PaymentAccountTest::test_an_admin_can_change_an_account_to_any_status_and_turn_a_disabled_one_back_on']),
                self::item('branches.accounts_log', 'Account log (Admin and branch)', '/admin/accounts/logs',
                    'Every change to a branch account (added, edited, verified, rejected, activated, turned off, full number viewed) with who did it, their role, the reason and branch (the IP is in the CSV export only). Turning an account off from the branch needs a reason.',
                    ['As branch@, turn off an active account: a reason is asked for and it is refused without one.', 'As ops@, open Bank & UPI Accounts → "Account log": the change shows Active → Inactive, branch@ with username and role, the reason and branch; no IP column.', 'Filter by event, branch, dates and search by holder or person; click an account to see only its history.', 'Click "Log" on an account row: the log opens filtered to that account.', 'Export CSV: the file has the same filtered rows with masked numbers.', 'As branch@, open Bank & UPI Accounts → "Account log" (or "Log" on a row): only this branch’s accounts show, with no branch filter.'],
                    ['branch', 'ops'],
                    ['AccountLogTest']),
            ]),

            self::section('partner_portal', 'Partner portal', [
                self::item('partner.developers', 'API & Webhooks', '/partner/developers',
                    'The partner manages its own keys, webhook URLs and allowed IPs; secrets are never shown again.',
                    ['As developer@, generate a key (password asked), copy the secret.', 'Set the pay-in and payout webhook URLs and save.', 'Add an allowed IP (a whole-internet range is refused).', 'As a partner viewer, the page is not available.'],
                    ['developer', 'partner'],
                    ['ApiCredentialsTest::test_partner_developers_manage_their_own_keys_and_never_see_secrets', 'ApiCredentialsTest::test_partners_cannot_touch_another_partners_keys', 'ApiCredentialsTest::test_partner_viewers_cannot_open_the_developer_page', 'ApiCredentialsTest::test_partners_update_their_endpoints_and_ips']),
                self::item('partner.docs', 'API documentation & API Logs', '/partner/api-docs',
                    'How to sign requests, every endpoint, statuses and webhooks; API Logs lists the partner’s own calls (no bodies stored).',
                    ['Open API documentation: your key id is filled into the examples.', 'Make a few API calls (see "Partner API" below), then open API Logs: each call is listed with status and time.'],
                    ['developer'],
                    ['PartnerApiPagesTest']),
                self::item('partner.profile', 'Business profile', '/partner/profile',
                    'The partner’s details; its commission rates are visible only to finance roles.',
                    ['As partner@ (owner), rates are shown.', 'As developer@, rates are hidden.'],
                    ['partner', 'developer'],
                    ['ApiCredentialsTest::test_business_profile_shows_own_rates_only_to_finance_roles']),
                self::item('partner.transactions', 'Deposit & Withdrawal lists', '/partner/payins',
                    'The partner’s own pay-ins and payouts with status, timeline and webhooks (resend); never the branch or bank details.',
                    ['Open Payments › Deposit: only this partner’s pay-ins are listed.', 'Open one: timeline and webhooks, no proof and no bank line.', 'Resend a webhook from the drawer.', 'Open Payments › Withdrawal: the payouts list.'],
                    ['partner'],
                    ['TransactionScreensTest::test_each_portal_sees_only_what_it_may', 'WebhookDeliveryTest::test_partners_and_admin_can_resend_but_not_other_partners']),
                self::item('partner.accounts', 'Bank & UPI Accounts (partner)', '/partner/accounts',
                    'Active bank accounts and UPI IDs of the branches mapped to this partner, in the same layout as admin, read-only, with the full account number and UPI ID. The branch is not shown, and partners cannot change status or edit the account.',
                    ['As partner@, open Bank & UPI Accounts: only active accounts appear, with limits, full bank and UPI details, verification and status. No branch name, and no enable, disable or edit actions.', 'An inactive or unverified account is not listed.', 'Unmap a branch in Branch mapping: its accounts disappear.', 'A partner developer and a partner viewer can open the same read-only list.', 'With Section rollout on, the page shows for partners only when "Bank & UPI Accounts" is opened under Partner.'],
                    ['partner', 'developer'],
                    ['PartnerAccountsTest']),
            ]),

            self::section('api', 'Partner API', [
                self::item('api.ping', 'Health check', 'api:/v1/ping',
                    'Public: tells the partner the API is up.',
                    ['Open the URL in a browser: {"status":"ok", …}.'],
                    ['guest'],
                    ['PartnerApiTest::test_ping_is_public']),
                self::item('api.security', 'Signing, IP allow-list, rate limit', 'api:/v1/payins',
                    'Every call is signed (key id, timestamp, nonce, HMAC signature), must come from an allowed IP, is rate-limited per partner and logged.',
                    ['Send a call without signature: 401 with a stable error code.', 'Repeat the same nonce: refused.', 'Call from an IP not on the list: 403, visible in IP Management as "refused".', 'Use a revoked key: refused.'],
                    ['api'],
                    ['PartnerApiTest::test_unsigned_or_badly_signed_requests_are_refused_with_a_stable_error_shape', 'PartnerApiTest::test_old_timestamps_and_reused_nonces_are_refused', 'PartnerApiTest::test_a_revoked_key_stops_working', 'PartnerApiTest::test_calls_from_unlisted_ips_are_refused_and_an_empty_list_blocks_everything', 'PartnerApiTest::test_inactive_partners_and_disabled_payins_are_refused', 'PartnerApiTest::test_partners_are_rate_limited', 'PartnerApiTest::test_every_call_is_logged_without_bodies']),
                self::item('api.payin_create', 'Create a pay-in', 'api:/v1/payins',
                    'Returns the payment link for the customer; the same order sent again returns the same pay-in (safe retries).',
                    ['Use "Create test pay-in" at the top of this page, or a signed POST as in the API documentation.', 'Send the same order id again: the same pay-in comes back.', 'Send it with a different amount: 409.', 'Missing fields list each field; a return URL on another domain is refused.'],
                    ['api'],
                    ['PartnerApiTest::test_creating_a_payin_returns_a_payment_link_and_repeats_are_safe', 'PartnerApiTest::test_invalid_requests_list_the_fields', 'PartnerApiTest::test_return_urls_must_be_on_the_partners_domain']),
                self::item('api.payin_status', 'Pay-in status & lookup', 'api:/v1/payins/{reference}',
                    'Find a pay-in by our reference or the partner’s order id, many statuses at once. Cancelling was removed (client request 2026-11-18).',
                    ['GET by reference and by ?order_id=: same pay-in.', 'Another partner’s reference: 404.', 'POST /v1/payins/status with several ids.', 'POST /v1/payins/{id}/cancel: 404 (no cancelling).'],
                    ['api'],
                    ['PartnerApiTest::test_payins_are_found_by_id_or_order_id_and_only_by_their_partner', 'PartnerApiTest::test_many_statuses_at_once', 'PartnerApiTest::test_payins_cannot_be_cancelled']),
                self::item('api.payout_create', 'Create a payout & balance', 'api:/v1/payouts',
                    'The partner asks us to pay its customer; the next mapped branch is chosen by round robin. The partner’s balance is not checked, only the daily withdrawal limits (client request 2026-11-18). Payouts can’t be cancelled.',
                    ['Use "Create test payout" at the top of this page.', 'Ask for more than the balance: created.', 'Go over the partner’s daily withdrawal limit: refused (daily_limit_reached).', 'Same order id again: same payout; changed details: 409.', 'POST /v1/payouts/{id}/cancel: 404.'],
                    ['api'],
                    ['PayoutTest::test_a_payout_holds_amount_plus_fee_and_goes_to_the_branch_queue', 'PayoutTest::test_the_balance_is_not_checked_only_the_daily_withdrawal_limit', 'PayoutTest::test_branches_take_turns_whatever_balance_each_holds', 'PayoutTest::test_no_branch_available_is_reported_separately', 'PayoutTest::test_admin_is_alerted_about_short_branches_and_refused_payouts', 'PayoutTest::test_branches_without_a_rate_or_with_withdrawals_off_are_skipped_and_blocked_customers_refused', 'PayoutTest::test_repeats_are_safe_and_changed_details_are_refused', 'PayoutTest::test_payouts_cannot_be_cancelled', 'PayoutTest::test_payouts_need_them_enabled_and_respect_limits']),
            ]),

            self::section('checkout', 'Customer payment page', [
                self::item('checkout.page', 'Payment page', 'pay:/p/{token}',
                    'The customer sees the amount, the time left and the methods the partner allows (UPI, QR, bank transfer). Unknown links show "not found".',
                    ['Create a test pay-in (top of this page) and open its link on a phone-sized window.', 'Change one letter of the link: not found.', 'Reload several times: still works (views don’t use up the submit limit).'],
                    ['customer'],
                    ['CheckoutTest::test_the_page_shows_the_amount_and_methods_and_unknown_tokens_404', 'CheckoutTest::test_page_views_and_method_changes_do_not_use_up_the_submit_limit']),
                self::item('checkout.allocation', 'Account allocation (round robin)', 'pay:/p/{token}',
                    'Choosing a method picks the next account in turn among active, verified accounts of mapped branches, within account, branch and partner limits.',
                    ['Create two pay-ins and choose UPI on both: different accounts are shown if two are active.', 'Switch method: a suitable account is chosen and the first is released.', 'Pause all accounts: the page says payment is unavailable.'],
                    ['customer', 'branch'],
                    ['CheckoutTest::test_choosing_a_method_allocates_an_account_and_reserves_its_capacity', 'CheckoutTest::test_accounts_are_used_in_turn', 'CheckoutTest::test_full_accounts_are_skipped_and_nothing_left_means_unavailable', 'CheckoutTest::test_only_mapped_active_branches_and_accounts_that_support_the_method_are_used', 'CheckoutTest::test_branch_and_partner_daily_limits_apply', 'ApprovalTest::test_a_topup_branch_can_use_what_is_left_after_approvals', 'CheckoutTest::test_the_page_only_offers_methods_an_account_can_take_now', 'CheckoutTest::test_every_switch_and_range_of_partner_branch_pair_and_account_is_respected', 'CheckoutTest::test_admin_is_alerted_once_when_customers_cannot_pay', 'CheckoutTest::test_switching_to_a_method_the_account_lacks_moves_to_another_account_and_releases_the_first']),
                self::item('checkout.submit', 'Submit UTR and screenshot', 'pay:/p/{token}',
                    'After paying, the customer enters the 12-digit UTR and uploads a screenshot, both required; the pay-in goes to the branch as "Pending". One UTR is one payment: a UTR on a pending or successful deposit (or a payout) is refused with a message saying which, and Admin is alerted; only a declined / expired / cancelled / failed one releases it (accepted, noted for the branch).',
                    ['Try to submit without a UTR or without a screenshot: the button stays disabled.', 'Upload a screenshot, enter a 12-digit UTR and submit: the page shows "pending".', 'Reuse the first UTR on a third pay-in while the first waits: refused, "already submitted… pending"; Admin gets an alert.', 'Approve the first, then reuse its UTR: refused, "already used for a successful payment".', 'Decline a pay-in, then reuse its UTR: accepted, noted in the branch queue.'],
                    ['customer'],
                    ['CheckoutTest::test_the_customer_submits_a_screenshot_and_a_utr', 'CheckoutTest::test_a_pending_or_successful_utr_is_refused_and_only_a_declined_one_released', 'UtrUniquenessTest::test_a_deposit_and_a_payout_never_share_a_utr', 'UtrUniquenessTest::test_the_database_refuses_a_second_holder_even_without_the_app_check', 'CheckoutTest::test_a_customer_who_submitted_proof_frees_their_account_slot']),
                self::item('checkout.expiry', 'Expiry', 'pay:/p/{token}',
                    'Unpaid pay-ins expire at the partner’s time limit and free the account; submitted ones never expire. There is no cancelling.',
                    ['Leave a pay-in open past its time: the page shows "expired".', 'A submitted pay-in stays pending.'],
                    ['customer'],
                    ['CheckoutTest::test_expiry_releases_capacity_and_the_page_expires_on_the_spot', 'CheckoutTest::test_submitted_payins_do_not_expire']),
                self::item('checkout.support', 'Support contact & legal pages', 'pay:/legal/{slug}',
                    'The payment page footer shows the support phone from Global Settings and links to published content pages.',
                    ['Set the support contact in Global Settings and publish a page in Content pages.', 'Open a payment link: the footer shows the contact and the page link; the page opens without login.'],
                    ['customer', 'admin'],
                    ['PlatformAdministrationTest::test_global_settings_hold_alerts_the_payment_page_contact_and_reasons', 'PlatformAdministrationTest::test_published_pages_are_public_and_never_run_html']),
            ]),

            self::section('deposits', 'Deposits (approval), transactions & webhooks', [
                self::item('deposits.hub', 'Deposit and Withdrawal pages', '/branch/payins',
                    'Payments › Deposit holds All deposits (opens first), Manual Deposit, Manual Entry, Unsettled UTR and UTR Reconciliation as tabs, with the bank entry bar on the Manual Entry tab only; Payments › Withdrawal holds All withdrawals (opens first), Manual Payout and UTR Reconciliation. Every list follows the period picked (Today by default) strictly; open deposits / payouts / cases from before it are counted in a banner (“N older … still waiting · Show them”) that widens the period to show them (client request 2026-11-18). Partners see Deposit and Withdrawal as their lists.',
                    ['As operator@, open Payments › Deposit: it opens on All deposits; Manual Deposit counts what waits, Unsettled UTR counts open lines.', 'Leave a deposit pending until the next day: it is still under All deposits › Pending (period Today), as on Manual Deposit.', 'Open the other Deposit tabs: no bank entry bar. From the Manual Entry tab, add a bank line with a waiting deposit’s UTR and amount: toast "approved automatically", Manual Deposit shows it under Approved.', 'Open each tab: the menu keeps Deposit marked; UTR Reconciliation from Withdrawal marks Withdrawal.', 'A role without statements.view has no Manual Entry tab; without statements.create, no bank entry bar.', 'Section rollout: close Manual Entry only: its tab disappears, the others stay. Open only the Payments › Withdrawal group: admin sees Manual Payout and All withdrawals, not Deposit.', 'As partner@, Payments › Deposit / Withdrawal are the pay-in and payout lists.'],
                    ['operator', 'admin', 'partner'],
                    ['PaymentHubTest::test_every_deposit_tab_shares_the_hub_and_only_manual_entry_has_the_bank_entry', 'PaymentHubTest::test_withdrawal_tabs_and_the_utr_tab_follow_the_direction', 'PaymentHubTest::test_the_bank_entry_needs_statements_create_and_partners_get_the_list_only', 'PaymentHubTest::test_each_tab_is_its_own_section_rollout_item_and_all_withdrawals_split_from_transactions', 'TransactionScreensTest::test_lists_filter_by_partner_branch_and_date']),
                self::item('deposits.queue', 'Manual Deposit queue', '/branch/deposits',
                    'Pay-ins submitted to this branch’s accounts, as cards or a list, with the customer’s UTR / screenshot. Admin sees every branch at /admin/deposits.',
                    ['Submit a UTR on a test pay-in, then as operator@ open Manual Deposit: it is there.', 'Switch between cards and list.', 'A pay-in paid into another branch is not shown.', 'As admin, /admin/deposits shows all branches.'],
                    ['operator', 'admin'],
                    ['TransactionScreensTest::test_the_queue_shows_submitted_pay_ins_to_their_branch_only']),
                self::item('deposits.approve', 'Approve a deposit', '/branch/deposits',
                    'Approving with the bank UTR books commissions (rounded to the paisa) and the ledger in one step, only once; pair rates override defaults; a top-up branch’s allowance shrinks.',
                    ['Click Approve, enter the bank UTR (12 digits) and confirm: status Success.', 'Open Reports › Commission Report for today: partner fees − branch commission = margin.', 'Approve another with the same bank UTR, on any account or branch: refused, naming the deposit that holds it.', 'A pair without rates can’t be approved.'],
                    ['operator'],
                    ['ApprovalTest::test_approving_books_commission_and_the_ledger_in_one_step', 'ApprovalTest::test_commissions_round_half_up_to_the_paisa', 'ApprovalTest::test_pair_rates_override_the_defaults_and_a_negative_margin_is_booked_as_such', 'ApprovalTest::test_approval_needs_a_valid_bank_utr_that_is_not_already_used_on_the_account', 'UtrUniquenessTest::test_a_bank_utr_approves_one_deposit_on_any_account_or_branch', 'UtrUniquenessTest::test_two_payouts_cannot_be_paid_with_one_utr', 'ApprovalTest::test_without_rates_nothing_is_approved', 'ApprovalTest::test_a_pay_in_is_booked_only_once', 'ApprovalTest::test_a_topup_branch_allowance_shrinks_by_what_it_received']),
                self::item('deposits.auto_approve', 'Auto-approve on a bank match', '/branch/statements',
                    'A branch enters (or imports) the UTR and amount that reached its account; a waiting deposit with that UTR and exact amount is approved by itself, and moved there first if it waited at another mapped branch. A different amount, a deliberate hold, an unmapped branch, or a customer never shown that branch’s account stays for a person. Global Settings can turn it off.',
                    ['As a branch, open Payments › Deposit and use the New statement line bar (any tab), enter the customer’s UTR and the amount: toast "approved automatically", the deposit is Success.', 'Enter a line at another branch for a deposit waiting at the first, whose customer was shown that branch’s account earlier: it moves and is approved; Admin and the first branch get an alert. Never shown it: a Wrong branch case for Admin.', 'Enter a different amount: not approved, an Amount mismatch case opens.', 'Enter the same UTR on a second branch’s line: nothing approved, Admin alerted.', 'Turn it off in Global Settings: a match only links the line.'],
                    ['operator', 'admin'],
                    ['AutoApproveDepositTest::test_the_branch_enters_utr_and_amount_and_the_waiting_deposit_is_approved', 'AutoApproveDepositTest::test_a_line_entered_before_the_customers_utr_approves_when_the_utr_arrives', 'AutoApproveDepositTest::test_money_at_another_branch_moves_the_deposit_there_and_approves_it', 'AutoApproveDepositTest::test_a_deposit_the_branch_reported_not_in_its_bank_is_moved_and_approved', 'AutoApproveDepositTest::test_a_branch_not_mapped_for_deposits_leaves_it_to_admin', 'AutoApproveDepositTest::test_a_different_amount_or_a_deliberate_hold_is_never_approved_by_itself', 'AutoApproveDepositTest::test_with_auto_approval_off_the_branch_approves_by_hand', 'AutoApproveDepositTest::test_a_customer_never_given_that_account_is_not_moved_by_itself', 'AutoApproveDepositTest::test_another_branchs_utr_typed_on_a_bank_line_is_refused_and_admin_alerted', 'AutoApproveDepositTest::test_a_fake_utr_declined_earlier_does_not_block_the_real_customer_later']),
                self::item('deposits.duplicates', 'Duplicates & fraud guards', '/branch/deposits',
                    'A double click on the partner’s site makes one deposit (409 duplicate_request with the first link). A second deposit can’t take a UTR another one holds (pending or successful), at any branch. Approving with a UTR other than the customer’s needs a note and alerts Admin; approvals no bank line confirms after the Global Settings hours alert Admin.',
                    ['Create two pay-ins for the same customer and amount within 2 minutes: the second is refused with the first one’s link.', 'Enter a pending deposit’s UTR on another deposit (any branch): refused; Admin gets one alert.', 'Approve with a bank UTR that isn’t the customer’s: the note is required, Admin gets an alert.', 'Approve one by hand with no bank line: after the set hours Admin is alerted once.'],
                    ['operator', 'admin'],
                    ['DuplicateSafetyTest::test_a_double_click_on_the_partners_site_creates_one_deposit', 'DuplicateSafetyTest::test_a_second_deposit_with_the_same_utr_is_refused_at_any_branch', 'DuplicateSafetyTest::test_approving_with_another_utr_than_the_customers_needs_a_note_and_tells_admin', 'DuplicateSafetyTest::test_admin_is_alerted_once_about_approvals_no_bank_line_confirms']),
                self::item('deposits.hold_decline', 'Hold & decline', '/branch/deposits',
                    'Hold puts a deposit on "Payment hold"; decline needs a reason and frees the account; only the receiving branch or Admin may decide.',
                    ['Hold a pending deposit: status Payment hold.', 'Decline it with a reason: status Declined, the partner gets a webhook.', 'Log in as another branch: you can’t act on it.'],
                    ['operator'],
                    ['ApprovalTest::test_hold_then_decline_releases_the_reservation_and_notifies_the_partner', 'ApprovalTest::test_only_the_receiving_branch_or_admin_may_decide']),
                self::item('deposits.received_amount', 'Customer paid a different amount', '/branch/deposits',
                    'Only the order amount is ever approved (client request 2026-11-17: the partner’s site has the order amount and it can’t be changed there). A different amount is declined, by the branch or Admin. If the branch typed the bank line wrong (₹100 for ₹1,000), Admin corrects the line and it matches.',
                    ['Create a ₹5,000 pay-in and submit a UTR. Approve: the amount is read-only (₹5,000).', 'Add a ₹500 bank line with that UTR: Manual Entry shows Unsettled · Amount mismatch with only Decline (branch) or Decline / Edit (Admin).', 'Try to approve it from Manual Deposit: refused, the bank shows ₹500.', 'Decline: the line shows Amount mismatch and Deposit declined, and stays unsettled.', 'Admin › Manual Entry › Edit the line to ₹5,000 on another pay-in: it matches and settles.'],
                    ['operator', 'admin'],
                    ['ApprovalTest::test_only_the_order_amount_is_approved', 'ApprovalTest::test_partners_see_received_amount_equal_to_the_order_amount', 'StatementMatchingTest::test_an_amount_mismatch_is_never_approved_only_declined_or_corrected_by_admin', 'StatementMatchingTest::test_a_declined_amount_mismatch_keeps_its_case_and_is_never_approved_late']),
                self::item('deposits.transactions', 'Transactions & drawer', '/admin/transactions',
                    'All pay-ins (and payouts at /admin/transactions/payouts) with search by reference, order id or UTR; the drawer shows timeline, proof, webhooks, bank line and audit. Branches see /branch/payins. The Payments pages and their drawers show only the actual amount in every portal, never net, fees, commission, margin or ledger lines (people share screenshots of them; client request 2026-12-01).',
                    ['Search by a UTR: the pay-in is found.', 'Open the drawer and go through each tab.', 'As admin, branch and partner, check the lists and drawers under Deposit, Withdrawal, Chargebacks and Payout returns: only the amount, no Net / Charged / Owed / Fee / commission / margin, no Ledger tab.', 'The screenshot proof opens for admin and the receiving branch only.'],
                    ['admin', 'branch'],
                    ['TransactionScreensTest::test_each_portal_sees_only_what_it_may', 'TransactionScreensTest::test_search_finds_by_reference_order_id_and_utr', 'TransactionScreensTest::test_payment_proofs_are_shown_only_to_admin_and_the_receiving_branch']),
                self::item('deposits.webhooks', 'Webhooks to partners', '/admin/transactions',
                    'Signed webhooks for submitted / approved / declined pay-ins and payouts, retried with growing waits, then marked failed; Admin and the partner can resend. Private network URLs are refused on servers.',
                    ['Set a webhook URL on the partner (e.g. a webhook.site address).', 'Approve a deposit: the drawer › Webhooks shows the delivery; the receiver gets a signed request.', 'Use a URL that fails: attempts are retried, then "failed" and an alert appears in the bell.', 'Click Resend.'],
                    ['admin', 'partner'],
                    ['WebhookDeliveryTest', 'ApprovalTest::test_partners_get_webhooks_for_submitted_and_decided_pay_ins_only_with_a_url']),
            ]),

            self::section('payouts', 'Payouts', [
                self::item('payouts.queue', 'Manual Payout (branch)', '/branch/payouts',
                    'Payouts assigned to the branch: start, record each bank transfer (amount, UTR, date, proof image/PDF; a payout may be paid in parts, hours or days apart) — it is Success and booked once the transfers add up — or "can’t pay" with a reason (releases the hold; the partner may retry).',
                    ['Create a test payout (top of this page); as operator@ it appears in Manual Payout.', 'Click Start, then Record transfer for half the amount with a UTR and a screenshot: it stays in To pay with “Paid … left to pay”, Can’t pay is gone, no ledger booking yet.', 'Record the next transfer for the rest (another UTR): status Success, drawer › Transfers lists both with Preview / Download.', 'Pay half before midnight and the rest after: each day’s settlement / Settlement Dashboard shows the half sent that day; the fees are on the second day.', 'Reusing a UTR, a future date, no proof or more than what is left is refused.', 'As partner@, the payout drawer shows both transfers and their proofs but no branch; the webhook log shows payout.partial after the first transfer and payout.success after the last.', 'Leave a payout half paid for over 24 hours: operator@ and ops@ get a “partly paid” alert (bell), once until another transfer is recorded.', 'On another payout, "Can’t pay" with a reason: status Failed.', 'A started payout stays in the "To pay" list.'],
                    ['operator'],
                    ['PayoutTest::test_paying_books_the_ledger_and_releases_the_hold', 'PayoutInPartsTest::test_a_payout_paid_in_two_parts_is_booked_once_when_they_add_up', 'PayoutInPartsTest::test_each_transfer_needs_a_proof_and_a_past_date', 'PayoutInPartsTest::test_the_partner_sees_each_transfer_and_its_proof_but_not_the_branch', 'PayoutInPartsTest::test_each_transfer_links_its_own_bank_line', 'PayoutInPartsTest::test_each_days_settlement_shows_what_was_sent_that_day', 'PayoutInPartsTest::test_parts_either_side_of_midnight', 'PayoutInPartsTest::test_the_partner_hears_of_each_part_by_webhook', 'PayoutInPartsTest::test_a_payout_left_half_paid_for_a_day_alerts_the_branch_and_admin_once', 'PayoutTest::test_a_failed_payout_releases_the_hold_and_the_partner_can_retry', 'PayoutTest::test_a_started_payout_stays_in_the_to_pay_list', 'PayoutTest::test_only_the_assigned_branch_or_admin_can_process_and_sees_the_full_details']),
                self::item('payouts.admin', 'Manual Payout (Admin) & reassign', '/admin/payouts',
                    'Admin sees every branch’s payouts, filters them by partner and branch as on Deposit, and can move a waiting or started payout (with its hold) to another branch, e.g. when the branch has no money. The Move dialog offers only branches that can take it and says why each other mapped branch can’t (not mapped, withdrawals off, no rate, outside its range, or which daily limit is full; client request 2026-11-29).',
                    ['Open Manual Payout as admin and pick one or more partners / branches in the filters: only their payouts are listed.', 'Pick a waiting or started payout and press Move: the list has only branches that can take it; under it, each other mapped branch with its reason.', 'Move it to an offered branch: that branch now sees it in To pay; the first no longer does.'],
                    ['admin'],
                    ['PayoutTest::test_admin_can_move_a_waiting_or_started_payout_and_its_hold_to_another_branch', 'PayoutTest::test_admin_filters_the_payout_queue_by_partner_and_branch']),
                self::item('payouts.history', 'Payout histories', '/partner/payouts',
                    'Payout history for Admin (/admin/transactions/payouts), branch (/branch/payout-history) and partner (/partner/payouts). The partner Balance page was taken out of the menu on 2026-11-14.',
                    ['Open each payout history and check the payout is listed.'],
                    ['partner', 'branch', 'admin'],
                    ['PayoutTest::test_the_balance_is_not_checked_only_the_daily_withdrawal_limit']),
            ]),

            self::section('reconciliation', 'Statements & reconciliation', [
                self::item('recon.manual_lines', 'Manual Entry (typed A/C statement lines)', '/branch/statements',
                    'The branch types bank statement lines; a credit with the deposit’s UTR + amount + account is linked (the branch still approves); an approved deposit is reconciled when its line arrives.',
                    ['Submit a UTR on a test pay-in, then add a statement line with the same UTR, amount and account: the deposit shows the bank line.', 'Approve it: the line shows Reconciled.', 'Add the same line twice: refused.', 'Approve with another UTR than the linked line: the line goes to review.'],
                    ['branch', 'operator'],
                    ['StatementMatchingTest::test_a_credit_with_the_deposits_utr_and_amount_is_linked_and_the_branch_still_approves', 'StatementMatchingTest::test_approving_with_another_utr_than_the_linked_line_sends_the_line_to_review', 'StatementMatchingTest::test_an_approved_deposit_is_reconciled_when_its_bank_line_arrives', 'StatementMatchingTest::test_a_line_that_arrives_before_the_customers_claim_links_itself_later', 'StatementMatchingTest::test_the_same_line_twice_and_the_same_utr_on_another_line_are_refused']),
                self::item('recon.decline', 'Decline a deposit paid with the wrong amount', '/branch/statements',
                    'A line whose UTR matches a waiting deposit but whose amount doesn’t shows the reason under its status and a Decline button (Admin and branch). Declining declines the deposit (Wrong amount); the line stays Unsettled · Amount mismatch until the customer submits the same UTR on a deposit of the amount the bank shows, which links to that line and is approved. No new statement line is needed.',
                    ['Submit a UTR on a ₹1,000 test pay-in, then add a ₹5,000 line with that UTR: the row shows "Amount mismatch" with both amounts and a Decline button.', 'Decline: the deposit is declined, the line stays Unsettled with the new reason.', 'Create a ₹5,000 pay-in and submit the same UTR: the line shows Approved.'],
                    ['branch', 'admin'],
                    ['StatementMatchingTest::test_a_deposit_declined_for_the_wrong_amount_leaves_its_line_waiting_for_the_right_one']),
                self::item('recon.duplicate_utr_typed', 'A UTR already entered can’t be typed again', '/branch/statements',
                    'Client request 2026-11-14: typing a bank line whose UTR is already on another line (any date, amount or account) is refused at once, instead of becoming a "Duplicate UTR" line. A branch user isn’t told about another branch’s line; Admin is, and is alerted when a branch types another branch’s UTR. Imported files still flag such a line as Duplicate UTR.',
                    ['As operator@, add a line with UTR 626812820491 ₹500; add it again with ₹700 or another date: refused, "already on a bank line".', 'As admin@, type the same UTR under another branch’s account: refused, with the account, date and amount of the existing line.', 'As another branch’s operator, type it: refused without details; admin@ gets “UTR used twice — check for fraud”.'],
                    ['operator', 'admin'],
                    ['StatementMatchingTest::test_the_same_line_twice_and_the_same_utr_on_another_line_are_refused', 'UtrUniquenessTest::test_a_statement_utr_already_on_another_accounts_line_is_refused', 'AutoApproveDepositTest::test_another_branchs_utr_typed_on_a_bank_line_is_refused_and_admin_alerted']),
                self::item('recon.edit_line', 'Admin corrects a bank line’s UTR / amount', '/admin/statements',
                    'Client request 2026-11-14: only Admin can change the UTR or amount of an unsettled bank line (Edit on the row, or Edit UTR / amount in its details). A reason is required and kept in the history; the line is matched again at once and may approve its waiting deposit. A UTR already on another line is refused. Branch users have no Edit.',
                    ['As operator@, type a line with a wrong UTR for a waiting test deposit: it is Unsettled.', 'As branch@, the row has no Edit button.', 'As admin@, open Payments › Deposit › Manual Entry, click Edit on that row, enter the right UTR and amount and a reason: the line links to the deposit and the case is settled.', 'Try a UTR already on another line: refused.'],
                    ['admin', 'branch', 'operator'],
                    ['StatementMatchingTest::test_only_admin_corrects_a_lines_utr_and_amount_and_it_is_matched_again']),
                self::item('recon.import', 'Import a bank statement (CSV / Excel)', '/branch/statements',
                    'Upload any bank CSV or Excel file; columns are guessed, you confirm the mapping (remembered per bank layout), see a preview and import. Duplicates are skipped.',
                    ['Click "Import", choose a bank statement file and the account.', 'Check the guessed columns, fix any, look at the preview and import.', 'Import the same file again: all rows skipped as duplicates.', 'Upload a non-statement file: a clear error.'],
                    ['branch'],
                    ['StatementImportTest::test_a_bank_csv_is_read_with_guessed_columns_matched_and_duplicates_skipped', 'StatementImportTest::test_an_excel_file_with_one_amount_column_and_cr_dr', 'StatementImportTest::test_unreadable_files_and_bad_mappings_are_explained', 'StatementParserTest']),
                self::item('recon.history', 'Statement History', '/branch/statements/imports',
                    'Every import of the branch with counts; the original file can be downloaded.',
                    ['Open Statement History after an import: it is listed with rows / matched / skipped.', 'Download the file.'],
                    ['branch'],
                    ['StatementImportTest::test_statement_history_lists_imports_of_the_branch_and_the_file_downloads']),
                self::item('recon.cases', 'Unsettled UTR cases', '/branch/unsettled',
                    'Lines that don’t match exactly become cases (amount mismatch, wrong branch, duplicate, no UTR…). They are linked by hand (same amount only) or closed with a reason. Admin sees all at /admin/unsettled.',
                    ['Add a line with a pending deposit’s UTR but a different amount: an "Amount mismatch" case opens.', 'Add a line without UTR, then link it by hand to a deposit of the same amount.', 'Close a case as "Not a customer payment".', 'Branches only see their own cases.'],
                    ['branch', 'admin'],
                    ['StatementMatchingTest::test_a_different_amount_opens_an_amount_mismatch_case', 'StatementMatchingTest::test_a_utr_of_another_branchs_deposit_is_a_wrong_branch_case', 'StatementMatchingTest::test_a_line_without_utr_is_linked_by_hand_only_to_the_same_amount', 'StatementMatchingTest::test_a_case_can_be_closed_as_not_a_customer_payment_or_returned_money', 'StatementMatchingTest::test_branches_see_only_their_own_lines_and_cases']),
                self::item('recon.late', 'Late payment (Admin approves late)', '/admin/unsettled',
                    'If a declined or expired deposit’s money shows up in the statement, a "Late payment" case opens and only Admin may approve it late (partner gets payin.success with late: true).',
                    ['Decline a deposit, then add its credit line: a Late payment case opens and an alert appears.', 'As admin, approve late from the case.'],
                    ['admin', 'branch'],
                    ['StatementMatchingTest::test_declining_a_deposit_whose_credit_was_found_opens_a_late_payment_case_admin_can_approve']),
                self::item('recon.utr', 'UTR Reconciliation & drawer Bank tab', '/admin/utr-reconciliation',
                    'The transaction-side view: each deposit / payout with its bank line and match result; payouts are reconciled with debit lines. Partners never see bank lines.',
                    ['In any search box (All deposits, Manual Deposit, Manual Payout, UTR Reconciliation, Chargebacks, Unsettled UTR, Manual Entry) type 3 digits of a UTR: every UTR containing them is listed; type more: the list narrows (client request 2026-11-29).', 'Open UTR Reconciliation (Deposit and Withdrawal) and pick partners / branches in the filters: only theirs are listed (client request 2026-11-29).', 'Filter by "Not matched".', 'Add a debit line with a paid payout’s UTR: it becomes Reconciled.', 'In the transaction drawer › Bank, compare the two sides.'],
                    ['admin', 'branch'],
                    ['StatementMatchingTest::test_a_debit_is_reconciled_with_the_payout_paid_with_its_utr', 'StatementMatchingTest::test_the_transaction_drawer_compares_the_bank_line_but_partners_never_see_it']),
            ]),

            self::section('finance', 'Settlement & finance', [
                self::item('finance.settlements', 'Settlement', '/admin/settlements',
                    'Per-party settlements with per-pair lines (what the platform owes / is owed), calculated daily at the cut-off or on demand.',
                    ['Approve a few deposits, then click "Calculate now": each partner and branch gets a settlement with lines per pair.', 'Open one: the breakdown adds up.'],
                    ['finance', 'admin'],
                    ['SettlementTest::test_a_settlement_shows_each_partys_position_with_the_breakdown', 'SettlementTest::test_the_daily_run_follows_the_cut_off_set_in_global_settings']),
                self::item('finance.payments', 'Record settlement payments', '/admin/settlements',
                    'Record money actually paid per pair (partial allowed); what is left carries into the next settlement. A partner can’t be paid out what running payouts still hold.',
                    ['Record a partial payment on a line: it shows as partly paid.', 'Calculate again: the rest carries forward.', 'Try to pay a partner more than is free: refused.'],
                    ['finance'],
                    ['SettlementTest::test_a_partial_payment_carries_forward_into_the_next_settlement', 'SettlementTest::test_paying_a_partner_out_leaves_what_payouts_in_progress_hold']),
                self::item('finance.adjustments', 'Adjustments (maker–checker)', '/admin/settlements/adjustments',
                    'Top-up, correction or goodwill: one admin requests with a reason, a different admin approves or rejects. A correction can close an unsettled case.',
                    ['As finance@, request a correction with a reason.', 'Try to approve it yourself: refused.', 'As admin@, approve it: the position changes.', 'Request another and reject it with a note.'],
                    ['finance', 'admin'],
                    ['SettlementTest::test_adjustments_need_a_second_admin_and_topups_fund_partner_payouts', 'SettlementTest::test_a_correction_can_resolve_an_unsettled_case_and_rejections_keep_the_note']),
                self::item('finance.commissions', 'Commissions', '/admin/commissions',
                    'Commissions earned per partner / branch / pair from the amounts fixed at approval.',
                    ['Open Commissions for today: totals match the approved deposits’ ledger lines.'],
                    ['finance'],
                    ['SettlementTest::test_the_commissions_page_adds_up_the_snapshotted_commissions']),
                self::item('finance.party_views', 'Branch / partner menus: same names, Finance = settlement dashboard', '/branch/settlement-dashboard',
                    'Client request 2026-11-14: Admin, branch and partner menus use the same names. Bank & UPI Accounts is its own menu item; Payments = Deposit, Withdrawal, Chargebacks, Payout returns (admin also Refunds). Branch Finance shows only Branch Settlement Dashboard, partner Finance only Partner Settlement Dashboard; neither has Reports. Their Balance, Settlement list and Reports pages are closed (by URL too).',
                    ['As branch@, check the menu: Dashboard, Bank & UPI Accounts, Payments (Deposit, Withdrawal, Chargebacks, Payout returns), Statement History, Finance › Branch Settlement Dashboard, System; no Reports.', 'As branch@, open /branch/balance, /branch/settlements and /branch/reports: each sends you to the dashboard with “This section isn’t open yet”.', 'As partner@, the same: Finance › Partner Settlement Dashboard only; /partner/balance, /partner/settlements and /partner/reports are closed.', 'As admin@, Bank & UPI Accounts is its own menu item (not under Network).'],
                    ['branch', 'partner', 'operator'],
                    ['SettlementTest::test_partners_and_branches_see_only_their_own_settlements_and_side', 'SectionRolloutTest::test_branch_and_partner_reports_balance_and_settlement_list_are_retired']),
                self::item('finance.settlement_dashboard', 'Settlement Dashboard', '/admin/settlement-dashboard/admin',
                    'Admin, Branch and Partner Settlement Dashboards (as in the client’s system): for a period, Deposit and Withdraw (count, amount, commission and rate), Commission, Settlement, Chargeback, Current Balance (before settlement payments) and Net Balance (after), from the ledger like settlements. Chargebacks count on their approval day.',
                    ['As admin@, open the three dashboards; switch Today / Yesterday / 7 Days and a custom range; filter by partner and branch.', 'Approve a deposit: Deposit and Commission move; Current Balance = deposit − commission.', 'Approve a chargeback: today’s Chargeback line shows it (branch +, partner −), not the deposit’s day.', 'As branch@, the Branch Settlement Dashboard shows only this branch (filter by partner); as partner@, own totals and no branches.'],
                    ['admin', 'branch', 'partner'],
                    ['SettlementDashboardTest::test_the_branch_sees_the_days_deposits_and_later_the_chargeback_on_its_approval_day', 'SettlementDashboardTest::test_each_portal_sees_only_its_own_side']),
                self::item('finance.reversals', 'No deposit refunds', '/admin/chargebacks',
                    'Deposit refunds are not used (client request 2026-11-18): there is no Refunds menu and no way to record one. Chargebacks and payout returns stay.',
                    ['Payments menu (Admin): Deposit, Withdrawal, Chargebacks, Payout returns; no Refunds.', '/admin/refunds: not found.'],
                    ['ops', 'finance'],
                    ['ReversalsAndAlertsTest::test_deposits_cannot_be_refunded']),
                self::item('finance.chargebacks', 'Chargebacks', '/branch/payins?status=success',
                    'The branch raises a chargeback on an approved deposit with the bank’s notice (no UTR is asked for since 2026-10-26); Admin approves it (booked that day: partner −amount, branch +amount) or rejects it. The deposit stays Success.',
                    ['As operator@, open Deposit › All deposits, click Chargeback on a successful deposit, upload the bank’s notice (PDF or image), keep or lower the amount and send.', 'An amount above the deposit, or no notice, is refused; no UTR is asked for.', 'As ops@, open Chargebacks: preview the notice, approve. The deposit still shows Success with the chargeback beside it.', 'Calculate settlements: today’s show the chargeback on its own line (partner −, branch +).', 'Raise another and reject it with a note: nothing is booked and the branch can raise it again.', 'As partner@, Chargebacks shows only the approved one, without the notice.', 'Section rollout: with Deposit open but Chargebacks closed, the tab, column and button are gone.'],
                    ['operator', 'ops', 'partner'],
                    ['ChargebackTest::test_a_raised_chargeback_books_nothing_until_admin_approves_it', 'ChargebackTest::test_no_utr_is_needed_and_the_amount_is_at_most_the_deposit', 'ChargebackTest::test_a_rejected_chargeback_books_nothing_and_can_be_raised_again', 'ChargebackTest::test_who_may_raise_and_approve', 'ChargebackTest::test_it_lands_in_the_settlement_of_the_approval_day_not_the_deposits', 'ChargebackTest::test_chargebacks_and_the_settlement_dashboard_are_their_own_section_rollout_items']),
                self::item('finance.payout_returns', 'Payout returns', '/partner/payouts?status=success',
                    'A paid payout (or part of it) came back to the branch’s bank. The partner (or Admin for it) raises “Not received”; the branch (or another admin) confirms the amount that came back with the bank’s proof (no UTR is asked for since 2026-10-26), booked that day (branch −amount, partner +amount, fees kept), or rejects it. The payout stays Success; the partner gets payout.returned.',
                    ['As partner@, open Payments › Withdrawal, click Not received on a paid payout, write what the customer said and send.', 'On a payout paid in 3 parts, tick 2 of them in Not received (as partner@ and as ops@): the branch sees both with their UTRs, confirms one, and the other stays open.', 'As operator@, open Payout returns: the request waits with Confirm / Reject.', 'Confirm it: on a payout paid in parts, choose the transfer that bounced; enter the amount (up to that transfer), the date it came back and a PDF. More than that transfer or a future date is refused; no UTR is asked for.', 'Later the other transfer bounces too: partner@ raises Not received again, the branch confirms it on the other transfer; a transfer can’t be returned twice.', 'The payout still shows Paid with the return beside it; partner@ sees the amount but not the proof.', 'Calculate settlements and open the Settlement Dashboard: today shows the return on its own line (partner +, branch −).', 'Raise another and reject it with a note: nothing is booked, partner@ sees the note and can raise it again.', 'As operator@, click Record return on a paid payout: booked at once.', 'As ops@, raise one for the partner: you can’t confirm your own; finance@ can.', 'Section rollout: with Withdrawal open but Payout returns closed, the Returns tab, column and buttons are gone.'],
                    ['partner', 'operator', 'ops', 'finance'],
                    ['PayoutReturnTest::test_a_raised_return_books_nothing_until_the_branch_confirms_what_came_back', 'PayoutInPartsTest::test_one_transfer_bounces_and_comes_back_and_later_the_other_too', 'PayoutInPartsTest::test_several_payments_are_reported_at_once_and_checked_one_by_one', 'PayoutReturnTest::test_the_amount_is_at_most_the_payout_and_no_utr_is_needed', 'PayoutReturnTest::test_a_rejected_return_books_nothing_and_can_be_raised_again', 'PayoutReturnTest::test_the_branch_may_record_a_return_it_found_itself', 'PayoutReturnTest::test_who_may_raise_confirm_and_see_the_proof', 'PayoutReturnTest::test_it_lands_in_the_settlement_of_the_confirmation_day_not_the_payouts', 'PayoutReturnTest::test_payout_returns_are_their_own_section_rollout_item']),
            ]),

            self::section('reporting', 'Dashboards & reports', [
                self::item('reporting.admin_dashboard', 'Admin dashboard', '/admin',
                    'Live KPIs, pay-in vs payout chart, outcome and "needs attention" for a chosen period; refreshes every 30 seconds.',
                    ['Switch between Today, 7 days, This month and a custom range.', 'Approve a deposit and wait 30 seconds: the figures move.'],
                    ['admin'],
                    ['ReportingTest::test_the_admin_dashboard_shows_live_figures_for_the_period', 'ReportingTest::test_periods_follow_business_days']),
                self::item('reporting.party_dashboards', 'Branch & partner dashboards', '/branch',
                    'The same dashboard showing only the branch’s or partner’s own side.',
                    ['As branch@ and partner@, open the dashboard: only your own figures.'],
                    ['branch', 'partner'],
                    ['ReportingTest::test_partners_and_branches_see_their_own_side_only']),
                self::item('reporting.reports', 'Reports & exports', '/admin/reports',
                    'Branch / Partner Deposit and Withdrawal reports (Reports menu, one page each), with each branch and partner and its rate; CSV / Excel exports are prepared in the background, downloadable only by who asked, deleted after 7 days. Amounts show with no ₹ sign and no commas, e.g. 123456.32, on screen and in the files (client request 2026-11-29).',
                    ['As admin, open Reports › Branch Deposit Report and pick a period: the preview shows; amounts and totals look like 123456.32 (no ₹, no commas).', 'Click Export › Excel: the file is ready after a moment; download it.', 'Branch and partner have no Reports since 2026-11-14 (see finance.party_views).'],
                    ['admin'],
                    ['ReportingTest::test_each_portal_gets_only_its_own_deposit_and_withdrawal_reports', 'ReportingTest::test_the_deposit_and_withdrawal_reports_list_each_branch_and_partner_with_its_rate', 'ReportingTest::test_exports_are_prepared_downloaded_by_their_owner_only_and_deleted_after_seven_days']),
            ]),

            self::section('platform', 'Platform administration', [
                self::item('platform.settings', 'Global Settings', '/admin/settings',
                    'Settlement cut-off (timezone + time), deposit-waiting alert, payment-page support contact, reasons for declining / failing.',
                    ['Change the alert to 45 minutes and save.', 'Enter 3 minutes: refused (5 to 1,440).', 'Add a reason, rename one, switch one off; "Other" can’t be switched off.', 'As a viewer admin, the page is read-only.'],
                    ['admin'],
                    ['PlatformAdministrationTest::test_global_settings_hold_alerts_the_payment_page_contact_and_reasons']),
                self::item('platform.pages', 'Content pages', '/admin/settings/pages',
                    'Terms, privacy, help… written in Markdown; published pages are public at /legal/{slug}; HTML is never run.',
                    ['Create a page with a heading, publish it, open /legal/{slug} logged out.', 'A draft page is not found.', 'Put <script>alert(1)</script> in the body: nothing runs.'],
                    ['admin', 'guest'],
                    ['PlatformAdministrationTest::test_published_pages_are_public_and_never_run_html']),
                self::item('platform.ip', 'IP Management', '/admin/ip-management',
                    'Every partner’s allowed IPs and which addresses called in the last 7 days (refused calls highlighted).',
                    ['Open IP Management: each partner with its allow-list and callers.'],
                    ['admin'],
                    ['PlatformAdministrationTest::test_ip_management_lists_every_partners_allow_list']),
                self::item('platform.audit', 'Audit Logs', '/admin/audit-logs',
                    'Every recorded action with before → after, IP and request id; the Security tab (Admin only) shows logins and refusals. Branches see their own users’ actions at /branch/audit-logs.',
                    ['Change a setting, then find it in Audit Logs with before → after.', 'Open the Security tab.', 'As branch@, only your branch’s actions are listed.'],
                    ['admin', 'branch'],
                    ['PlatformAdministrationTest::test_audit_logs_admin_sees_all_and_a_branch_only_its_users']),
                self::item('platform.alerts', 'Alerts (bell)', '/settings/notifications',
                    'The bell shows alerts for the people who can act (deposits waiting, payouts to pay, failed webhooks, adjustments…); each person turns each alert on or off. No e-mail (client request 2026-11-25).',
                    ['Let a submitted deposit wait past the alert time: branch users get a bell alert.', 'Click the bell: open an alert, then "Mark all read"; its footer link is "Notification settings".', 'In Profile & settings › Notifications, switch an alert off and save: next time it doesn’t appear in the bell.'],
                    ['branch', 'admin'],
                    ['ReversalsAndAlertsTest::test_alerts_reach_the_people_who_can_act_in_the_bell', 'ReversalsAndAlertsTest::test_the_bell_shows_unread_alerts_and_preferences_are_saved']),
                self::item('platform.request-sound', 'Request sound (deposit / withdrawal)', '/dashboard',
                    'Every panel plays a sound when a new deposit or withdrawal request comes in, a clearly different sound for each (client requests 2026-11-25 and 2026-11-29). The speaker button in the top bar turns it off / on; Settings › Notifications plays each one.',
                    ['Open Settings › Notifications and press both play buttons: deposit = bright quick rising “ding-ding-ding”, withdrawal = lower two-tone “dee-doo, dee-doo”.', 'Open a panel and click once anywhere (browsers need a click before sound).', 'Submit a deposit on the payer page: within ~10 s, the deposit chime.', 'Create a payout: within ~10 s, the withdrawal two-tone.', 'Click the speaker button: off (no sound); click again: on, with the deposit chime as a test.', 'As another branch, a deposit for this branch makes no sound.'],
                    ['admin', 'branch', 'partner'],
                    ['RequestPulseTest::test_it_reports_the_newest_submitted_deposit_in_scope', 'RequestPulseTest::test_guests_are_refused']),
                self::item('platform.rollout', 'Section rollout', '/admin/section-rollout',
                    'Super admins open sections one at a time for the client: while rollout is on, everyone else sees only the open menu items; closed pages send them back to the dashboard.',
                    ['As admin@, switch rollout on and open only Partners.', 'Log in as ops@ in another browser: the menu shows Dashboard, Partners and Profile only; /admin/branches sends you back to the dashboard.', 'As branch@ and partner@: only the sections opened on their portal tabs.', 'Switch rollout off: everyone sees everything again.', 'As ops@, /admin/section-rollout and /admin/qa-checklist are refused.'],
                    ['admin', 'ops', 'branch', 'partner'],
                    ['SectionRolloutTest']),
                self::item('platform.qa', 'This QA Checklist', '/admin/qa-checklist',
                    'This page (super admins only): mark results, re-run automated tests, create test pay-ins / payouts. Local and staging only.',
                    ['Mark a row Pass with a note: your name and the time show.', 'Click Re-run on a row: Queued → Running → Passed within a minute (Horizon must be running).'],
                    ['admin'],
                    ['QaChecklistTest']),
            ]),

            self::section('safety', 'Data safety & code rules (automated only)', [
                self::item('safety.database', 'Database safety rules', null,
                    'Rules enforced by the database itself: balanced ledger journals, append-only ledger and events, one booking per transaction, unique UTRs per account, no negative reservations, valid statuses.',
                    ['Nothing to click: run the automated tests.'],
                    ['system'],
                    ['SchemaConstraintsTest']),
                self::item('safety.architecture', 'Code structure rules', null,
                    'Only the Ledger module books money; domain code doesn’t depend on screens; screens don’t query the database directly.',
                    ['Nothing to click: run the automated tests.'],
                    ['system'],
                    ['ArchitectureTest']),
            ]),
        ];
    }

    /**
     * @return array<string, array{key: string, name: string, url: string|null, description: string, steps: list<string>, login: list<string>, tests: list<string>}>
     */
    public static function items(): array
    {
        $items = [];

        foreach (self::sections() as $section) {
            foreach ($section['items'] as $item) {
                $items[$item['key']] = $item;
            }
        }

        return $items;
    }

    /**
     * The full address to open: "api:" and "pay:" paths live on the API and
     * payment-page hosts, everything else on the portal host.
     */
    public static function address(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        [$host, $path] = str_contains($url, ':/') ? explode(':', $url, 2) : ['app', $url];

        return Hosts::url($host, $path);
    }

    /**
     * @param  list<array{key: string, name: string, url: string|null, description: string, steps: list<string>, login: list<string>, tests: list<string>}>  $items
     * @return array{key: string, title: string, items: list<array{key: string, name: string, url: string|null, description: string, steps: list<string>, login: list<string>, tests: list<string>}>}
     */
    private static function section(string $key, string $title, array $items): array
    {
        return ['key' => $key, 'title' => $title, 'items' => $items];
    }

    /**
     * @param  list<string>  $steps
     * @param  list<string>  $login
     * @param  list<string>  $tests
     * @return array{key: string, name: string, url: string|null, description: string, steps: list<string>, login: list<string>, tests: list<string>}
     */
    private static function item(string $key, string $name, ?string $url, string $description, array $steps, array $login, array $tests): array
    {
        return compact('key', 'name', 'url', 'description', 'steps', 'login', 'tests');
    }
}
