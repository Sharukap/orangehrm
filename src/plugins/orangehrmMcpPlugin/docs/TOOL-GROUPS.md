# MCP tool groups: inventory and proposal

Status: **implemented** on branch `mcp-token-scope` (PR #1978), commit `4af99cc4a`,
2026-12-27. Written 2026-12-21 from a code read of every GET tool in the four served
modules (PIM, Leave, Attendance, Time); the decisions below are the ones built.
See [How it is built](#how-it-is-built) for the files and
[Related access rules](#related-access-rules) for what else limits a connection.

## The problem

The MCP Configuration screen switches tools per **API class**. An administrator
reads each row as a switch for a **kind of data**. Those are not the same thing:
turning off *Employee Supervisor* removes the `/supervisors` tools, but the
supervisor relationship is still returned or inferable from eight other classes.
The same holds for job data, comments and termination status.

Grouping the rows only helps if a group owns a *kind of data* wherever it
appears, not just a bundle of endpoints. This document records what each tool
actually returns, and proposes groups built from that.

## Scope of the inventory

119 GET routes in `/api/v2/{pim,leave,attendance,time}/`; **107 have catalog rows**
(the tools on the screen), across 79 API classes; 36 ship with read on.
Classes with no row (validation oracles, `OptionalFieldAPI`,
`ReportingMethodConfigurationAPI`, `CurrentDateTimeAPI`, time-format/period) are out of scope.

## Cross-cutting findings

1. **Identity is everywhere.** Almost every per-employee response embeds the
   same block: `empNumber, firstName, middleName, lastName, employeeId,
   terminationId`. A non-null `terminationId` (or the "(Past Employee)" suffix in
   report rows) is the past-employee flag. It cannot be removed per group without
   breaking every tool, so it is treated as a baseline, not a group.
2. **Three shared models carry other groups' data.**
   - `EmployeeDetailedModel` (EmployeeAPI and MyInfoAPI `model=detailed`):
     `jobTitle`, `subunit`, `empStatus`, `supervisors[]`.
   - `MyInfoDetailedModel` (MyInfoAPI `model=summary`): `jobTitle`, `subunit`.
   - Leave models (`LeaveRequestDetailedModel`, `LeaveDetailedModel`, `LeaveModel`,
     `OverlapLeaveModel`): `leaveBalances` / `leaveBalance` and `lastComment`.
3. **Filters and sort fields are oracles.** You can ask "who is in subunit X" or
   "who reports to Y" without the value ever being returned:
   - `EmployeeSearchFilterParams::ALLOWED_SORT_FIELDS` (`jobTitle.jobTitleName`,
     `empStatus.name`, `subunit.name`, `supervisor.firstName`). It is shared by
     EmployeeAPI, EmployeeAllowedReportToEmployeeAPI, ProjectAdminAPI and
     EmployeeLeaveEntitlementAPI.
   - `supervisorEmpNumbers` on EmployeeAPI.
   - `jobTitleId` / `subunitId` / `empStatusId` / `locationId` on EmployeeAPI,
     EmployeeCountAPI, the leave-request APIs, EmployeeLeaveEntitlementAPI,
     LeaveReportDataAPI and TimeReportDataAPI (`name=attendance`).
4. **Complement endpoints reveal what they exclude.**
   - The `*/allowed` skill, language and license tools list what the employee
     does *not* have.
   - `report-to/allowed` lists everyone except the employee's supervisors and
     subordinates.
5. **Two classes take their domain from a parameter.**
   - EmployeeAttachmentAPI uses `screen` (personal, contact, emergency,
     dependents, immigration, qualifications, tax, salary, job, report-to,
     membership). All of them sit behind one data group, so turning off Salary
     does not hide salary attachments.
   - EmployeeCustomFieldAPI: each custom field is defined on one of those same
     screens.
6. **PIM report data carries everything.** Its 16 display groups cover identity,
   personal, contact, emergency, dependents, immigration, job, contract,
   termination, salary (amount decrypted, plus bank account and routing
   numbers), supervisors, subordinates, qualifications, memberships and custom
   fields. It also has no accessible-employee filter (Admin-only by API
   permission).
7. **Free text written by others** appears in:
   - leave comments, including `lastComment` embedded in request and leave responses;
   - punch notes;
   - timesheet entry comments;
   - timesheet action-log comments (approver);
   - termination notes;
   - immigration, skill and salary comments;
   - attachment descriptions;
   - custom field values.

## Groups

Each group **owns**:
- **classes** — turning the group off removes those tools (the current gate, unchanged);
- **fields** in shared responses — stripped from other tools' responses when the
  group is off;
- **params** — removed from other tools' input schemas and rejected at
  dispatch when the group is off;
- **screens** — the `screen` values the group owns, for attachments, custom
  fields and PIM report display groups.

### Baseline (not a switch)

**Employee identity**: `empNumber`, names, `employeeId`, `terminationId`,
`includeEmployees`, `nameOrId`/`name`/`employeeId` search. On whenever any
employee-facing group is on. **Decided:** past-employee status is part of identity
and is never stripped.

### PIM

| Group | Classes | Owns fields / params / screens elsewhere |
|---|---|---|
| **Employee directory** | EmployeeAPI (default model), MyInfoAPI (default model), EmployeeCountAPI | — |
| **Personal details** | EmployeePersonalDetailAPI, EmployeePictureAPI | screen `personal`; report group 1 personal fields |
| ↳ **Government IDs** *(sensitive, sub-group of Personal)* | — | fields `ssnNumber`, `sinNumber` in EmployeePersonalDetailModel. They appear nowhere else (not in any report display field), so the split is clean. |
| **Contact details** | EmployeeContactDetailsAPI | screen `contact`; report group 2 |
| **Emergency contacts & dependents** *(third-party PII)* | EmpEmergencyContactAPI, EmployeeDependentAPI | screens `emergency`, `dependents`; report groups 3, 4 |
| **Job** | EmployeeJobDetailAPI, EmployeeWorkShiftAPI | fields `jobTitle`, `subunit`, `empStatus` in EmployeeDetailedModel and MyInfoDetailedModel; params `jobTitleId`, `subunitId`, `empStatusId`, `locationId` everywhere; sort `jobTitle.*`, `empStatus.*`, `subunit.*`; screen `job`; report group 6 job fields |
| **Contract & termination** *(sensitive)* | EmploymentContractAPI, EmployeeTerminationAPI | field `employeeTerminationRecord` in job details; report group 6 `empCont*`, `termination*` fields |
| **Reporting lines** | EmployeeSupervisorAPI, EmployeeSubordinateAPI, EmployeeAllowedReportToEmployeeAPI | field `supervisors[]` in EmployeeDetailedModel; param `supervisorEmpNumbers`; sort `supervisor.*`; screen `report-to`; report groups 8, 9 |
| **Compensation** *(sensitive)* | EmployeeSalaryComponentAPI, EmpUsTaxExemptionAPI | screens `salary`, `tax`; report group 7 except fields 71-74 |
| ↳ **Banking** *(sensitive, sub-group of Compensation)* | — | field `directDebit{id,routingNumber,account,amount,accountType}` in EmployeeSalaryModel; report display fields 71-74 (`ddAccountNumber`, `ddAccountType`, `ddRoutingNumber`, `ddAmount`). These are the only two structured places bank data is returned. |
| **Immigration** *(sensitive)* | EmployeeImmigrationRecordAPI | screen `immigration`; report group 5 |
| **Qualifications & memberships** | EmployeeSkillAPI, EmployeeEducationAPI, EmployeeLanguageAPI, EmployeeWorkExperienceAPI, EmployeeLicenseAPI, the three `*/allowed` APIs, EmployeeMembershipAPI | screens `qualifications`, `membership`; report groups 10-15 |
| **Documents** *(sensitive)* | EmployeeAttachmentAPI | none of its own: `screen` is limited to the screens of groups that are on |
| **Custom fields** | CustomFieldAPI, EmployeeCustomFieldAPI | none of its own: values are limited to fields whose screen belongs to a group that is on; report group 16 the same way |
| **PIM reports** *(sensitive)* | PimReportAPI, PimDefinedReportAPI, PimReportDataAPI | **Decided: strip columns.** See "PIM report column stripping" below. |
| **PIM setup** | TerminationReasonConfigurationAPI | — |

### Leave

| Group | Classes | Owns fields elsewhere |
|---|---|---|
| **Leave setup** | HolidayAPI, LeaveTypeAPI, LeavePeriodAPI, WorkWeekAPI, EligibleLeaveTypeAPI, LeaveReportAPI | — |
| **Leave balances & entitlements** | EmployeeLeaveBalanceAPI, LeaveBalanceAPI, LeaveEntitlementAPI, EmployeeLeaveEntitlementAPI, ValidationLeaveEntitlementValueAPI, LeaveReportDataAPI | `leaveBalances` in LeaveRequestDetailedModel; `leaveBalance` in LeaveDetailedModel |
| **Leave requests** | MyLeaveRequestAPI, EmployeeLeaveRequestAPI, LeaveAPI, EmployeeLeaveAPI, LeaveOverlapAPI | — |
| **Leave comments** *(free text by others)* | LeaveCommentAPI, LeaveRequestCommentAPI | `lastComment` in every leave model |

### Attendance

| Group | Classes |
|---|---|
| **Attendance setup** | AttendanceConfigurationAPI, TimezonesAPI |
| **Attendance records** | MyAttendanceRecordAPI, EmployeeAttendanceRecordAPI, AttendanceRecordAPI, EmployeeLatestAttendanceRecordAPI, EmployeeAttendanceSummaryAPI, the four punch-in/out overlap APIs |

### Time

| Group | Classes | Notes |
|---|---|---|
| **Projects & customers** | ProjectAdminAPI (an employee picker, served under `/time`), CustomerAPI, ProjectAPI, ProjectActivityAPI, CopyProjectActivityAPI | `projectAdmins[]` (ProjectAPI `model=detailed`) is identity + role. Acceptable within this group. |
| **Timesheets** | MyTimesheetAPI, EmployeeTimesheetAPI, EmployeeTimesheetListAPI, DefaultTimesheetAPI, MyTimesheetItemAPI, EmployeeTimesheetItemAPI, TimesheetActionLogAPI, TimesheetCommentAPI | Entries name project/customer/activity. Treat Timesheets as requiring Projects. |
| **Time reports** | TimeReportAPI, TimeReportDataAPI | `name=attendance` requires Attendance records; `employee`/`project`/`activity_detailed` require Timesheets. Job filters are owned by Job. |

### PIM report column stripping

Each display field maps to the group that owns it, by display group id and, for
groups 6 and 7, by field id. Group 6 is split between Job and
Contract & termination; group 7 between Compensation and Banking. Custom fields
(group 16) map by each field's screen.

- **PimReportDataAPI:** remove the values of fields whose owner is off from every
  row. Keep `empNumber` and the identity fields.
- **PimReportAPI:** remove the same columns from `headers`, so the column list
  matches the data, and recompute `meta.headers` counts.
- **Saved filter criteria:** stripping columns does not help when the filter
  itself is the leak. A report filtered by pay grade or age group still reveals
  who matches, through which rows come back. So if any criterion belongs to a
  group that is off (pay grade → Compensation; age group, gender →
  Personal; job title, employment status, sub unit, location, joined date,
  service period → Job; education, skill, language → Qualifications), the
  report is **refused**, not stripped.
- If every non-identity column is stripped, the report returns identity only.
  That is correct, not an error.

### Defaults: sensitive groups ship off

**Decided:** a group is sensitive if it contains any class that the catalog
marks `sensitivity: 10`, or if it is a sensitive sub-group. Sensitive groups ship
with read **off**, and no write is ever on by default.

| Sensitive group | Why |
|---|---|
| Compensation | EmployeeSalaryComponentAPI, EmpUsTaxExemptionAPI are 10 |
| Banking | sub-group of Compensation; account and routing numbers |
| Immigration | EmployeeImmigrationRecordAPI is 10 |
| Contract & termination | EmploymentContractAPI is 10 |
| Documents | EmployeeAttachmentAPI is 10 |
| PIM reports | PimReportDataAPI is 10 |
| Government IDs | sub-group of Personal; SSN/SIN |

Every one of these classes already ships off today, so this changes no current
default. It does fix the rule for the future: a group's sensitivity is the
highest sensitivity of anything it owns, and a sensitive group cannot ship on.
A sub-group can be on only when its parent is on. Turning off a parent turns
off its sub-groups.

Residual for Banking and Government IDs: free text can still mention them
(`salComments`, salary-screen attachments and custom fields, personal-screen
attachments). The structured values are removed; free text is not parsed.

### Dependencies

Timesheets → Projects & customers. Time reports → Timesheets (or Attendance
records for `name=attendance`). Documents and Custom fields → at least one
screen-owning group.

## Residual leaks accepted and documented, not enforced

Stripping these would break the feature the tool exists for:

- TimesheetActionLogAPI `performedEmployee` names the approver, usually the supervisor.
- EmployeeTimesheetListAPI is scoped to timesheets the caller can approve, which implies reporting.
- `allowedActions` on leave requests hints whether the caller is the approver.
- Leave `lengthHours` and LeaveOverlapAPI `isWorkShiftLengthExceeded` reveal shift length.
- Attendance summary lists every accessible employee, even with zero hours (a directory).

The screen should say this plainly: **groups control what the assistant is
offered; the user's role permissions remain the data boundary.**

## How it is built

| Piece | File | What it does |
|---|---|---|
| Group definitions | `Tool/ToolGroups.php` | 25 groups. Each lists the classes, response fields, params, sort prefixes, PIM screens, report column aliases and report filter fields it owns, plus `parent` and `sensitive` |
| Enforcement | `Service/ToolGroupPolicy.php` | `assertArguments()` refuses an off group's params, sort fields, screens, and saved reports that filter on it; `filterPayload()` strips its fields, custom fields, report columns and headers; `filterInputSchema()` drops its params from `tools/list` |
| Wiring | `Tool/RestDispatcher.php`, `Method/ToolsListHandler.php`, `config/McpPluginConfiguration.php` | the dispatcher checks arguments after the permission gate and filters every 2xx response; `tools/list` filters each schema |
| Screen data | `Tool/ApiCatalog.php` (`getGroupedByDataGroup`), `Api/McpConfigAPI.php` | modules → groups → endpoints; `subGroups` saved alongside the permission rows and recorded in the config-change audit |
| Screen | `client/.../mcpConfig/McpConfig.vue` | "Data Access": one row per group with Sensitive / Partly on badges and "Show N tools"; Bank details and Government IDs as sub-rows |
| Tests | `test/Service/ToolGroupPolicyTest.php` | 19 tests: argument refusals, field and report stripping, schema filtering, sub-group rules |

Rules as built:

- **A group is on** when any of its classes has read enabled. Ticking a group
  writes every class row in it; an untouched "Partly on" group is left as it is
  on save. Ticking Timesheets also ticks Projects & customers.
- **Sub-groups** (Bank details, Government IDs) own no classes. Their switches are
  `hs_hr_config` keys `mcp.config.group.<key>`, absent means off, and a sub-group
  counts as on only while its parent is on. No migration was needed.
- **Refusals** are `INVALID_PARAMS` with category `AUTHORIZATION` and name the
  group to turn on: `... the "<label>" data group is turned off for MCP on this
  instance`.
- **Stripping runs after the caller's own permission check**, so it can only
  narrow what they would see in the web UI.
- **Not built yet:** the guard test that walks every model a served class can
  return and fails on any attribute owned by no group. Until it exists, a field
  added to a shared model is returned by default.

## Related access rules

Built alongside the groups; recorded here because they answer the same
question, "what can an assistant reach".

- **Read-only.** `ApiVerb::supported()` is `[read]`. The tool factory builds no
  write tool, and since `b25a36428` `ToolPolicyGate` also refuses any other verb
  whatever a switch or row in the database says ("MCP is read-only on this
  release"). The `mcp:read` hint on the OAuth client screen is accurate for that
  reason.
- **At least one role.** The config API refuses to save MCP as enabled with no
  user role allowed, and the screen warns as soon as the last role is unticked.
- **Token confinement.** A token issued to an AI-assistant client always carries
  `mcp:read` and is refused with `403 insufficient_scope` on every path except
  `/api/mcp`, REST reads included. A token-authenticated request leaves no
  session behind. Details in the README, section 4.19.
- **Changing the configuration.** Every call is checked against the current
  settings, so turning a group off takes effect on the next call. The server
  declares `listChanged: false`, so a connected assistant keeps its old tool list:
  removed tools are refused when called, and newly enabled tools appear only after
  the assistant reconnects. Data already returned stays in the conversation.

## Findings in the REST layer itself (outside MCP, affect the web UI too)

MCP enforces the same checks as REST, so these are not MCP bugs. MCP does make
them cheaper to exploit at scale. Each needs a separate ticket.

| # | Finding | Status |
|---|---|---|
| 1 | EmployeeTerminationAPI getOne loads by `id` only; never checks it belongs to `{empNumber}` (`Api/EmployeeTerminationAPI.php:80-84`, `Dao/EmployeeTerminationDao.php:44-47`). Any caller with access to one employee can read any termination record. | **verified** |
| 2 | LeaveOverlapAPI GET calls `markApprovedLeaveAsTaken()`: a read tool writes (`Api/LeaveOverlapAPI.php:216`). Housekeeping, but breaks "reads never write". | **verified** |
| 3 | EmployeeCountAPI counts the whole organisation, with no accessible-employee filter. Admin-only API permission. | unverified at runtime |
| 4 | Supervisor/subordinate lists are not filtered to accessible employees (`Dao/EmployeeReportingMethodDao.php:56-80`); `supervisors[]` in EmployeeDetailedModel likewise. | unverified at runtime |
| 5 | ProjectAPI `onlyAllowed=false` skips the accessible-project restriction; with `model=detailed`, it lists all projects and their admins. | unverified |
| 6 | TimeReportDataAPI `activity_detailed` has no employee-scope filter (`orangehrmTimePlugin/Dao/ProjectDao.php:427-450`). | unverified |
| 7 | ProjectActivityAPI / CopyProjectActivityAPI check project id existence, not accessibility. | unverified |
| 8 | The `my_leave_entitlements_and_usage` report accepts another employee's `empNumber`. | unverified |
| 9 | EmployeeSubordinateAPI uses the supervisor sort-field list (`Api/EmployeeSubordinateAPI.php:159`). | bug, low impact |
