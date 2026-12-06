<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister;

use OCA\TimeSister\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;

/**
 * `timesister: {api, version, jobs, billing}` – if the entry is missing, the
 * app is not installed. `jobs: 1` since 0.6.0: the Job endpoints are there;
 * `jobs: 2` since 0.7.0: counter-proposals per recipient in a market;
 * `jobs: 3` since 0.7.2: weekly numbers per person and the capacity check;
 * `jobs: 4` since 0.7.4: the weekly numbers carry the non-billable booked
 * hours. `billing: 1` since 0.7.6: billing marks as records of kind
 * `billing`, feed only for those who may.
 * `absences: 1` since 0.9.0. `team_backup: 1` since 0.10.0: the team
 * backup as a ZIP with restore and move on the admin page. `privacy_notice: 1`
 * since 0.10.2: GET /team/privacy and the record `setting/privacy`.
 * `derived_lead: 1` since 0.11.0: the role Lead follows from the project
 * leads, `/me.lead_of`, Leads read customers. `lead_reach` (0.12.0, a
 * Lead's default `edit` for the people on their projects) is gone since
 * 0.14.0. `lead_scope: 1` since 0.14.0: members see themselves, Leads their
 * projects, Team Admins everything – name cards of others and the
 * customers of their projects for Leads; `booking_reports: 1`: the kinds `booking-report` and `billable`;
 * `job_fits: 1`: POST /jobs/fits. `quotes: 1` since 0.16.0: project statuses
 * `draft`, `quoted`, `declined`, the project's `team`, `currency` and
 * work package `rate` in the budgets – only for Team Admins and the
 * project's Leads. `quotes: 2` since 0.16.0: also the kind `quote` (Team
 * Admins, Leads the quotes naming them or of their projects); the project
 * statuses above stay. `quotes: 3` since 0.27.0: the quote as a subtree –
 * `budgets`, `project_draft`, `budget_ids`, statuses `negotiation` and
 * `verbal`. `cost_rates: 1` since 0.16.0: the person's `cost_rates`
 * (hourly cost from a day on), read by Team Admins alone. `invoices: 1`
 * since 0.16.0: the kind `invoice` (Team Admins, Leads their drafts), the
 * pattern `invoice_number` in `setting/settings` and the team's counter
 * through /invoices/next-number. `invoice_template: 1` since 0.16.0: the
 * team's Word template for invoices under /templates/invoice (Team Admins).
 * `quote_template: 1` since 0.34.0: the team's Word template for quotes
 * under /templates/quote, the same way; both templates are read by every
 * member, written by Team Admins. `credit_limit: 1` since 0.35.0: the
 * field `credit_limit` in `setting/office_costs`.
 * `entries: 1` since 0.17.0: the app holds the team's time entries –
 * named time calendars, feeds read by the server, GET /entries by role; the
 * shares matrix (/team/access, 0.5.0 to 0.16.x) is gone. `invoicing: 1`
 * since 0.18.0: invoices are issued on the server (POST /invoices/{key}/issue,
 * reverse, paid), frozen with a ledger and a SHA-256 chain; team setting
 * `invoicing`. `invoice_documents: 1` since 0.19.0: the server renders the
 * PDF with the Swiss QR bill, stores it in the team's folder (team setting
 * `documents`), hashes it into the ledger, serves a watermarked preview
 * and writes the daily chain head file. `e_invoice: 1` since 0.20.0: the
 * stored PDF is PDF/A-3 with the EN 16931 XML inside (ZUGFeRD), an
 * XRechnung file for customers who ask for it, the tax case, the QR
 * reference with a QR-IBAN. `invoice_export: 1` since 0.20.0: CSV, DATEV
 * Buchungsstapel and ledger exports, the hand-over to an accounting
 * system and webhooks. `vat_lines: 1` since 0.21.0: VAT rate and mode
 * (taxable or pass-through) per invoice line, sums per rate, pass-through
 * items and the total frozen and in every document and export.
 * `costs: 1` since 0.21.0: cost positions `costs[]` in a budget (module
 * «costs», `settings.modules.costs`), checked and stored. `receipts: 1`
 * since 0.22.0: receipts with files, approval, invoicing from receipts;
 * `receipts: 2` since 0.27.0: a Team Admin takes an approval back
 * (POST /receipts/{key}/reopen, `reopened_by`/`reopened_on`);
 * `document_tree: 1`: one root per team (`documents.root`) with a fixed
 * scheme, quote PDFs through the server, the project dossier.
 * `expense_fixing: 1` since 0.23.0 (replaces `expense_reports`): assigning
 * a receipt approves it; expense reports are fixed like invoices –
 * number, frozen lines, PDF with receipt copies, ledger.
 * `invoice_handover: 1` since 0.24.0: team setting `invoicing_mode` and
 * the hand-over of a draft to the accounting system that issues it
 * (POST /invoices/{key}/handover, …/handover/revoke). `invoice_handover: 2`
 * since 0.24.1: the accounting system's PDF stored (PUT
 * /invoices/{key}/external-document, setting `invoicing_mode.archive_pdf`),
 * its cancellation noted (POST …/external-cancelled).
 * `templates: 1` since 0.25.0: the team's own project templates as the
 * record kind `template` (Leads and Team Admins read, Team Admins write,
 * a Lead their own). `templates: 2` since 0.25.1: the owner is
 * `data.created_by`, kept by the server (a Lead changes and removes their
 * own even after a Team Admin's change); team setting `settings.catalogs`;
 * `billing_plan`, `work_packages[].group` and `.role` in a budget.
 * `advances: 1` since 0.26.0: invoice positions `advance` and
 * `advance_deduction` (with `invoice`, the advance's key); an advance
 * invoice is titled so and is a partial invoice (326) in the e-invoice.
 * `invoice_layout: 1` since 0.26.1: an invoice's `layout` (grouping by
 * level, appended tables per level, per tag and the state of the budget),
 * `positions[].path` and `.tags`, frozen on issue and drawn in the PDF.
 * `customer_types: 1` since 0.29.0: the team's own customer types in
 * `settings.customer_types` (`[{id, name}]`); a customer's `type` is any key
 * of that form, no longer only one of the four defaults.
 * `expense_table: 1` since 0.30.0: one expense table – a receipt's
 * `category`, `factor`, `rate`, `template`, `quantity`; settling by the
 * person or a Team Admin over a period (frozen lines in the team's
 * currency, sums per category and rate, payout); the app's files stored
 * with the report; no ready, paid, server PDF or rule approval any more;
 * ECB rates as records `exchange_rate` (team setting `exchange_rates`).
 * `expense_table: 2` since 0.31.0: errors carry `code` and `field`
 * (API.md «Error codes»), `POST /expense-reports/{key}/documents` takes
 * the raw file (32 MiB, `?name=`), removed routes answer 410 `gone`.
 * `invoice_documents: 2` since 0.32.0 (one renderer, the Mac app): the
 * two-step issue – `issue` reserves number and chain link, `PUT
 * /invoices/{key}/document` files the app's PDF and closes –, `issue/cancel`,
 * the ledger lock while an issue is pending, `410` for `preview` and
 * `render`, no `document_state`; `?kind=xml` takes the app's XRechnung.
 * `quotes: 4` since 0.32.0: `texts`, `attachments`, `issued`, `POST
 * /quotes/{key}/issue`, the setting `quote_number`. `quote_documents: 1`
 * since 0.32.0: `POST /quotes/{key}/documents?kind=sent|signed`, `GET
 * /quotes/{key}/documents`, `documents[]` on the record. `quotes: 5` since
 * 0.51.0: cost positions of kind `section` (title only, `costs: 2`).
 * 0.50.0: the status `withdrawn`, `decided_on` and `lost_kind` on a quote. `invoice_layout: 2`
 * since 0.32.0: six appendices, every table from the client.
 * `fee_models: 1` since 0.33.0: work packages led by `amount`, the fee
 * model per budget (`fee_model`, `mean_rate`, `cap_mode`, `tolerance`
 * checked, the lock), a package's `level`, `settings.fee_model`, the
 * person's `level` on their own bookings in the category model,
 * `booking_levels` in the catalog, addenda in money, `level` and
 * `level_name` on `hours` lines, `bookings[].level`, the appendix
 * `by_level` and the issue checks of quotes and invoices (`no_levels`,
 * `level_rate_missing`, `amount_without_rate`).
 * `planning_rate: 1` since 0.37.0: `mean_rate` in every fee model;
 * `rule_receipts: 2`: the writer of an expense rule deletes its receipts (1 promised it, but the
 *   general rule for approved receipts won until 0.41.1).
 * `invoices_free: 1` since 0.38.0: an invoice's `project` and `budget` are
 * optional, `customer`, `payment_days`, `kind`, `companion` on the record,
 * the customer is required when issuing, the ledger payload of an issue
 * without `budget`, `POST /invoices/{key}/assign`. `invoice_plan_records: 1`:
 * the status `planned` with its `plan`. `entry_invoice: 1`: `GET /entries`
 * names each entry's `invoice`.
 * `advance_rules: 1` since 0.39.0: issuing checks an advance invoice's one
 * advance line, each deduction against an issued advance (`advance_unknown`,
 * `advance_deducted_twice`, `advance_amount`) and an expenses invoice's
 * `companion` (`companion_unknown`, in the ledger payload); a budget's
 * `plan_kind`. `expenses_separate: 1`: `invoicing.expenses_separate` in the
 * settings record. `receipts_by_customer: 1`: a receipt fits an invoice of
 * its project's customer; project, budget and cost position only with a
 * budget on the invoice and a cost position on the receipt.
 * Since 0.40.0 without a flag of their own (`bank_entries` and the bank import
 * are gone since 0.52.0): bank accounts in `setting/office_costs` (schema 2);
 * payments with `source`, `key`, `kind`; the invoice's `reference`;
 * `paid_on`/`bank_key` on receipts and expense reports
 * (POST /expense-reports/{key}/payment).
 * `references: 1` since 0.47.0: a budget's `reference_blocks` (at most 10,
 * one default) and `reference_block` on work packages, cost positions and
 * addenda; the customer's `expects_references`; an invoice's
 * `reference_block` and `references` (at most six lines), frozen on issue
 * (`…/fixed`, ledger payload when set); `references` in the body of
 * `POST /quotes/{key}/issue`, frozen in `issued`.
 * `invoicing_manual: 1` since 0.48.0: the team setting `invoicing_mode`
 * takes `manual` (the app issues; no ledger, `POST …/issue` 409
 * `invoicing_manual`); `PUT`/`GET /invoices/{key}/document?kind=pdf|docx|xml`
 * file and serve the app's own invoices, a second upload replacing the first.
 * `budget_currency: 1` since 0.51.0: a budget keeps its own valid `currency`;
 *   the project's currency only fills budgets without one (before: it replaced every budget's).
 * `jobs_restore: 1` since 0.52.0: POST /jobs/{key}/restore brings a deleted Job back from its
 *   tombstone, only for whoever deleted it (the sender); a new version, the same rules.
 * `salaries: 1` since 0.52.0: a person's `salaries` (monthly salary at 100 %, Team Admins only, like
 *   `cost_rates`) and the team's `payroll` rule in `setting/office_costs`.
 * `jobs: 6` since 0.52.0: POST /jobs/progress stores the hours as booked, above the volume too (before:
 *   capped at the Job's hours); reaching the volume still makes the Job Done.
 * `quotes: 6` since 0.52.0: GET /quotes/{key}/next-number – the number the issue would give, nothing taken.
 * `project_archive: 1` since 0.52.0: a project's `status_before_archive` (checked: null or a status other
 *   than `archived`), so bringing a project back gives the same status on every client.
 * `corrections: 3` since 0.41.0: a correction (record and POST
 * /entries/correct) also moves start and end – `from`/`to`, Team Admins and
 * Leads only (`correction_time_invalid`); 2 since 0.27.0 the record
 * `correction` per occurrence, 1 the endpoint.
 */
final class Capabilities implements ICapability {
	public function __construct(
		private IAppManager $appManager,
	) {
	}

	/** @return array{timesister: array{api: int, corrections: int, entry_lists: int, version: string, jobs: int, billing: int, absences: int, team_backup: int, privacy_notice: int, derived_lead: int, lead_scope: int, booking_reports: int, job_fits: int, jobs_restore: int, quotes: int, cost_rates: int, salaries: int, invoices: int, invoice_template: int, quote_template: int, credit_limit: int, entries: int, invoicing: int, invoice_documents: int, e_invoice: int, quote_documents: int, invoice_export: int, vat_lines: int, costs: int, receipts: int, document_tree: int, expense_fixing: int, invoice_handover: int, templates: int, advances: int, invoice_layout: int, customer_types: int, expense_table: int, fee_models: int, planning_rate: int, rule_receipts: int, invoices_free: int, invoice_plan_records: int, entry_invoice: int, advance_rules: int, expenses_separate: int, receipts_by_customer: int, references: int, invoicing_manual: int, budget_currency: int, project_archive: int}} */
	public function getCapabilities(): array {
		return [
			'timesister' => [
				'api' => Application::API_VERSION,
				'version' => $this->appManager->getAppVersion(Application::APP_ID),
				'jobs' => 6,
				'billing' => 1,
				'absences' => 1,
				'team_backup' => 1,
				'privacy_notice' => 1,
				'derived_lead' => 1,
				'lead_scope' => 1,
				'booking_reports' => 1,
				'job_fits' => 1,
				'jobs_restore' => 1,
				'quotes' => 6,
				'cost_rates' => 1,
				'salaries' => 1,
				'invoices' => 1,
				'invoice_template' => 1,
				'quote_template' => 1,
				'credit_limit' => 1,
				'entries' => 1,
				'invoicing' => 1,
				'invoice_documents' => 2,
				'e_invoice' => 1,
				'quote_documents' => 1,
				'invoice_export' => 1,
				'vat_lines' => 1,
				'costs' => 2,
				'receipts' => 2,
				'document_tree' => 1,
				'expense_fixing' => 1,
				'invoice_handover' => 2,
				'templates' => 2,
				'advances' => 1,
				'invoice_layout' => 2,
				'corrections' => 3,
				'entry_lists' => 1,
				'customer_types' => 1,
				'expense_table' => 2,
				'fee_models' => 1,
				'planning_rate' => 1,
				'rule_receipts' => 2,
				'invoices_free' => 1,
				'invoice_plan_records' => 1,
				'entry_invoice' => 1,
				'advance_rules' => 1,
				'expenses_separate' => 1,
				'receipts_by_customer' => 1,
				'references' => 1,
				'invoicing_manual' => 1,
				'budget_currency' => 1,
				'project_archive' => 1,
			],
		];
	}
}
