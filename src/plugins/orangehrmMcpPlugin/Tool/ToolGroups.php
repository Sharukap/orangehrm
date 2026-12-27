<?php

/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\Mcp\Tool;

/**
 * The MCP surface grouped by the kind of data it returns, rather than by API
 * class.
 *
 * An administrator reads a switch as "the assistant may see supervisors", not as
 * "the assistant may call EmployeeSupervisorAPI". Those differ: the supervisor
 * relationship also comes back inside the detailed employee model, through a
 * filter on the employee list, a sort field, and two PIM report display groups.
 * A group therefore owns a kind of data wherever it appears:
 *
 *  - `classes`       the API classes whose tools exist for this data. Turning the
 *                    group off turns those rows off (the existing per-class gate
 *                    does the refusing).
 *  - `fields`        top-level attributes this group owns inside *other* classes'
 *                    responses, keyed by API class. Removed from each record when
 *                    the group is off.
 *  - `params`        request parameters, by name, on any tool. Refused when the
 *                    group is off: a filter is an oracle even when the value is
 *                    never returned.
 *  - `sortPrefixes`  `sortField` values starting with any of these are refused.
 *  - `screens`       PIM screens (attachments, custom fields) this group owns.
 *  - `reportAliases` PIM report display-field aliases this group owns.
 *  - `reportFilters` PIM report filter-field names this group owns. A saved
 *                    report filtering on one is refused, because which rows come
 *                    back is itself the data.
 *
 * A sub-group (`parent`) owns no classes. It removes fields from its parent's
 * responses, is stored as its own switch, and is on only while its parent is.
 *
 * Product-owned and versioned with the code, like RestrictedApis. Identity --
 * names, employee ids, and past-employee status -- belongs to no group and is
 * never stripped: almost every employee-facing response carries it.
 *
 * The inventory behind these definitions is docs/TOOL-GROUPS.md.
 */
final class ToolGroups
{
    private const PIM = 'OrangeHRM\\Pim\\Api\\';
    private const LEAVE = 'OrangeHRM\\Leave\\Api\\';
    private const ATTENDANCE = 'OrangeHRM\\Attendance\\Api\\';
    private const TIME = 'OrangeHRM\\Time\\Api\\';

    public const DIRECTORY = 'pim_directory';
    public const PERSONAL = 'pim_personal';
    public const GOVERNMENT_IDS = 'pim_government_ids';
    public const CONTACT = 'pim_contact';
    public const EMERGENCY = 'pim_emergency_dependents';
    public const JOB = 'pim_job';
    public const CONTRACT = 'pim_contract_termination';
    public const REPORTING = 'pim_reporting';
    public const COMPENSATION = 'pim_compensation';
    public const BANKING = 'pim_banking';
    public const IMMIGRATION = 'pim_immigration';
    public const QUALIFICATIONS = 'pim_qualifications';
    public const DOCUMENTS = 'pim_documents';
    public const CUSTOM = 'pim_custom_fields';
    public const PIM_REPORTS = 'pim_reports';
    public const PIM_SETUP = 'pim_setup';
    public const LEAVE_SETUP = 'leave_setup';
    public const LEAVE_BALANCES = 'leave_balances';
    public const LEAVE_REQUESTS = 'leave_requests';
    public const LEAVE_COMMENTS = 'leave_comments';
    public const ATTENDANCE_SETUP = 'attendance_setup';
    public const ATTENDANCE_RECORDS = 'attendance_records';
    public const PROJECTS = 'time_projects';
    public const TIMESHEETS = 'time_timesheets';
    public const TIME_REPORTS = 'time_reports';

    /**
     * In screen order. Module keys match ApiCatalog's.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function all(): array
    {
        $employeeModels = [self::PIM . 'EmployeeAPI', self::PIM . 'MyInfoAPI'];
        $leaveCommentHosts = [
            self::LEAVE . 'EmployeeLeaveRequestAPI',
            self::LEAVE . 'MyLeaveRequestAPI',
            self::LEAVE . 'LeaveAPI',
            self::LEAVE . 'LeaveOverlapAPI',
        ];

        return [
            // ---------------------------------------------------------------- PIM
            self::DIRECTORY => [
                'module' => 'pim',
                'label' => 'Employee directory',
                'description' => 'Find employees by name or ID, and who the signed-in user is. '
                    . 'Names, employee IDs and past-employee status come back from almost every '
                    . 'employee tool and are not controlled by any group.',
                'classes' => [
                    self::PIM . 'EmployeeAPI',
                    self::PIM . 'MyInfoAPI',
                    self::PIM . 'EmployeeCountAPI',
                ],
            ],
            self::PERSONAL => [
                'module' => 'pim',
                'label' => 'Personal details',
                'description' => 'Date of birth, gender, marital status, nationality, driver\'s license, profile picture details.',
                'classes' => [self::PIM . 'EmployeePersonalDetailAPI', self::PIM . 'EmployeePictureAPI'],
                'screens' => ['personal'],
                'reportAliases' => [
                    'empBirthday', 'employeeNationality', 'empGender', 'maritalStatus',
                    'driversLicenseNumber', 'licenseExpiryDate', 'otherId',
                ],
                'reportFilters' => ['age_group', 'gender'],
            ],
            self::GOVERNMENT_IDS => [
                'module' => 'pim',
                'parent' => self::PERSONAL,
                'sensitive' => true,
                'label' => 'Government IDs (SSN, SIN)',
                'description' => 'Social security and social insurance numbers in personal details.',
                'fields' => [self::PIM . 'EmployeePersonalDetailAPI' => ['ssnNumber', 'sinNumber']],
            ],
            self::CONTACT => [
                'module' => 'pim',
                'label' => 'Contact details',
                'description' => 'Addresses, phone numbers and email addresses.',
                'classes' => [self::PIM . 'EmployeeContactDetailsAPI'],
                'screens' => ['contact'],
                'reportAliases' => ['address', 'homeTelephone', 'mobile', 'workTelephone', 'workEmail', 'otherEmail'],
            ],
            self::EMERGENCY => [
                'module' => 'pim',
                'label' => 'Emergency contacts & dependents',
                'description' => 'Names, phone numbers and dates of birth of people other than the employee.',
                'classes' => [self::PIM . 'EmpEmergencyContactAPI', self::PIM . 'EmployeeDependentAPI'],
                'screens' => ['emergency', 'dependents'],
                'reportAliases' => [
                    'ecname', 'ecHomeTelephone', 'ecWorkTelephone', 'ecRelationship', 'ecMobile', 'ecSeqNo',
                    'dependentName', 'dependentRelationship', 'dependentDateofBirth', 'edSeqNo',
                ],
            ],
            self::JOB => [
                'module' => 'pim',
                'label' => 'Job',
                'description' => 'Job title, employment status, job category, sub unit, location, joined date and work shift. '
                    . 'Also removes job filters and sorting from every other tool.',
                'classes' => [self::PIM . 'EmployeeJobDetailAPI', self::PIM . 'EmployeeWorkShiftAPI'],
                'fields' => array_fill_keys($employeeModels, ['jobTitle', 'subunit', 'empStatus']),
                'params' => ['jobTitleId', 'empStatusId', 'employmentStatusId', 'subunitId', 'locationId'],
                'sortPrefixes' => ['jobTitle.', 'empStatus.', 'subunit.'],
                'screens' => ['job'],
                'reportAliases' => [
                    'empJobTitle', 'empEmploymentStatus', 'empJobCategory', 'empJoinedDate', 'empSubUnit', 'empLocation',
                ],
                'reportFilters' => ['employment_status', 'service_period', 'joined_date', 'job_title', 'sub_unit', 'location'],
            ],
            self::CONTRACT => [
                'module' => 'pim',
                'label' => 'Contract & termination',
                'description' => 'Contract dates and file, termination date, reason and note.',
                'classes' => [self::PIM . 'EmploymentContractAPI', self::PIM . 'EmployeeTerminationAPI'],
                'fields' => [self::PIM . 'EmployeeJobDetailAPI' => ['employeeTerminationRecord']],
                'screens' => ['contract'],
                'reportAliases' => [
                    'empContStartDate', 'empContEndDate', 'terminationDate', 'empTerminationReason', 'terminationNote',
                ],
            ],
            self::REPORTING => [
                'module' => 'pim',
                'label' => 'Supervisors & subordinates',
                'description' => 'Who reports to whom. Also removes supervisors from employee records '
                    . 'and supervisor filters and sorting from every other tool.',
                'classes' => [
                    self::PIM . 'EmployeeSupervisorAPI',
                    self::PIM . 'EmployeeSubordinateAPI',
                    self::PIM . 'EmployeeAllowedReportToEmployeeAPI',
                ],
                'fields' => array_fill_keys($employeeModels, ['supervisors']),
                'params' => ['supervisorEmpNumbers'],
                'sortPrefixes' => ['supervisor.'],
                'screens' => ['report-to'],
                'reportAliases' => [
                    'subordinateFirstName', 'subordinateLastName', 'subReportingMethod', 'subordinateId',
                    'supervisorFirstName', 'supervisorLastName', 'supReportingMethod', 'supervisorId',
                ],
            ],
            self::COMPENSATION => [
                'module' => 'pim',
                'label' => 'Compensation',
                'description' => 'Salary components, pay grade, currency and US tax exemptions.',
                'classes' => [self::PIM . 'EmployeeSalaryComponentAPI', self::PIM . 'EmpUsTaxExemptionAPI'],
                'screens' => ['salary', 'tax'],
                'reportAliases' => [
                    'salPayGrade', 'salSalaryComponent', 'salAmount', 'salComments', 'salPayFrequency',
                    'salCurrency', 'salaryId',
                ],
                'reportFilters' => ['pay_grade'],
            ],
            self::BANKING => [
                'module' => 'pim',
                'parent' => self::COMPENSATION,
                'sensitive' => true,
                'label' => 'Bank details (direct deposit)',
                'description' => 'Account number, routing number, account type and amount of direct deposits.',
                'fields' => [self::PIM . 'EmployeeSalaryComponentAPI' => ['directDebit']],
                'reportAliases' => ['ddAccountNumber', 'ddAccountType', 'ddRoutingNumber', 'ddAmount'],
            ],
            self::IMMIGRATION => [
                'module' => 'pim',
                'label' => 'Immigration',
                'description' => 'Passport and visa records.',
                'classes' => [self::PIM . 'EmployeeImmigrationRecordAPI'],
                'screens' => ['immigration'],
                'reportAliases' => [
                    'empPassportNo', 'empPassportIssuedDate', 'empPassportExpiryDate', 'empPassportEligibleStatus',
                    'empPassportIssuedBy', 'empPassportEligibleReviewDate', 'empPassportComments', 'documentType',
                    'epSeqNo',
                ],
            ],
            self::QUALIFICATIONS => [
                'module' => 'pim',
                'label' => 'Qualifications & memberships',
                'description' => 'Skills, education, languages, work experience, licenses and memberships.',
                'classes' => [
                    self::PIM . 'EmployeeSkillAPI',
                    self::PIM . 'EmployeeAllowedSkillAPI',
                    self::PIM . 'EmployeeEducationAPI',
                    self::PIM . 'EmployeeLanguageAPI',
                    self::PIM . 'EmployeeAllowedLanguageAPI',
                    self::PIM . 'EmployeeWorkExperienceAPI',
                    self::PIM . 'EmployeeLicenseAPI',
                    self::PIM . 'EmployeeAllowedLicenseAPI',
                    self::PIM . 'EmployeeMembershipAPI',
                ],
                'screens' => ['qualifications', 'membership'],
                'reportAliases' => [
                    'expCompany', 'expJobTitle', 'expFrom', 'expTo', 'expComment', 'workExpSeqNo', 'expDuration',
                    'eduProgram', 'eduYear', 'eduGPAOrScore', 'empEduCode', 'getInstitute', 'getMajor',
                    'getStartDate', 'getEndDate',
                    'skill', 'skillYearsOfExperience', 'skillComments', 'empSkillCode',
                    'langName', 'langCompetency', 'langComments', 'langFluency', 'empLangCode', 'empLangType',
                    'empLicenseType', 'empLicenseIssuedDate', 'empLicenseExpiryDate', 'empLicenseCode', 'getLicenseNo',
                    'membershipName', 'subscriptionPaidBy', 'subscriptionAmount', 'membershipCurrency',
                    'subscriptionCommenceDate', 'subscriptionRenewalDate', 'membershipCode',
                ],
                'reportFilters' => ['education', 'language', 'skill'],
            ],
            self::DOCUMENTS => [
                'module' => 'pim',
                'label' => 'Employee attachments',
                'description' => 'File names and descriptions of attachments, limited to the screens '
                    . 'whose group is on: turning off Compensation also hides salary attachments.',
                'classes' => [self::PIM . 'EmployeeAttachmentAPI'],
            ],
            self::CUSTOM => [
                'module' => 'pim',
                'label' => 'Custom fields',
                'description' => 'Custom field values, limited to fields on screens whose group is on.',
                'classes' => [self::PIM . 'CustomFieldAPI', self::PIM . 'EmployeeCustomFieldAPI'],
            ],
            self::PIM_REPORTS => [
                'module' => 'pim',
                'label' => 'PIM reports',
                'description' => 'Run saved PIM reports. Columns belonging to a group that is off are removed; '
                    . 'a report that filters on such a group is refused.',
                'classes' => [
                    self::PIM . 'PimReportAPI',
                    self::PIM . 'PimDefinedReportAPI',
                    self::PIM . 'PimReportDataAPI',
                ],
            ],
            self::PIM_SETUP => [
                'module' => 'pim',
                'label' => 'PIM setup',
                'description' => 'Termination reasons.',
                'classes' => [self::PIM . 'TerminationReasonConfigurationAPI'],
            ],

            // -------------------------------------------------------------- Leave
            self::LEAVE_SETUP => [
                'module' => 'leave',
                'label' => 'Leave setup',
                'description' => 'Leave types, leave periods, work week, holidays and report definitions.',
                'classes' => [
                    self::LEAVE . 'HolidayAPI',
                    self::LEAVE . 'LeaveTypeAPI',
                    self::LEAVE . 'EligibleLeaveTypeAPI',
                    self::LEAVE . 'LeavePeriodAPI',
                    self::LEAVE . 'WorkWeekAPI',
                    self::LEAVE . 'LeaveReportAPI',
                ],
            ],
            self::LEAVE_BALANCES => [
                'module' => 'leave',
                'label' => 'Leave balances & entitlements',
                'description' => 'Entitlements, balances and usage reports. Also removes balances from leave requests.',
                'classes' => [
                    self::LEAVE . 'EmployeeLeaveBalanceAPI',
                    self::LEAVE . 'LeaveBalanceAPI',
                    self::LEAVE . 'LeaveEntitlementAPI',
                    self::LEAVE . 'EmployeeLeaveEntitlementAPI',
                    self::LEAVE . 'ValidationLeaveEntitlementValueAPI',
                    self::LEAVE . 'LeaveReportDataAPI',
                ],
                'fields' => [
                    self::LEAVE . 'EmployeeLeaveRequestAPI' => ['leaveBalances'],
                    self::LEAVE . 'MyLeaveRequestAPI' => ['leaveBalances'],
                    self::LEAVE . 'LeaveAPI' => ['leaveBalance'],
                ],
            ],
            self::LEAVE_REQUESTS => [
                'module' => 'leave',
                'label' => 'Leave requests',
                'description' => 'Leave requests and the individual leave days in them.',
                'classes' => [
                    self::LEAVE . 'MyLeaveRequestAPI',
                    self::LEAVE . 'EmployeeLeaveRequestAPI',
                    self::LEAVE . 'LeaveAPI',
                    self::LEAVE . 'EmployeeLeaveAPI',
                    self::LEAVE . 'LeaveOverlapAPI',
                ],
            ],
            self::LEAVE_COMMENTS => [
                'module' => 'leave',
                'label' => 'Leave comments',
                'description' => 'Comments on leave, often written by supervisors. Also removes the latest '
                    . 'comment that leave requests carry.',
                'classes' => [self::LEAVE . 'LeaveCommentAPI', self::LEAVE . 'LeaveRequestCommentAPI'],
                'fields' => array_fill_keys($leaveCommentHosts, ['lastComment']),
            ],

            // --------------------------------------------------------- Attendance
            self::ATTENDANCE_SETUP => [
                'module' => 'attendance',
                'label' => 'Attendance setup',
                'description' => 'Attendance settings and the time zone list.',
                'classes' => [self::ATTENDANCE . 'AttendanceConfigurationAPI', self::ATTENDANCE . 'TimezonesAPI'],
            ],
            self::ATTENDANCE_RECORDS => [
                'module' => 'attendance',
                'label' => 'Attendance records',
                'description' => 'Punch in and out times, notes and attendance summaries.',
                'classes' => [
                    self::ATTENDANCE . 'MyAttendanceRecordAPI',
                    self::ATTENDANCE . 'EmployeeAttendanceRecordAPI',
                    self::ATTENDANCE . 'AttendanceRecordAPI',
                    self::ATTENDANCE . 'EmployeeLatestAttendanceRecordAPI',
                    self::ATTENDANCE . 'EmployeeAttendanceSummaryAPI',
                    self::ATTENDANCE . 'AttendancePunchInRecordOverlapAPI',
                    self::ATTENDANCE . 'AttendancePunchOutRecordOverlapAPI',
                    self::ATTENDANCE . 'AttendanceEditPunchInRecordOverlapAPI',
                    self::ATTENDANCE . 'AttendanceEditPunchOutRecordOverlapAPI',
                ],
            ],

            // --------------------------------------------------------------- Time
            self::PROJECTS => [
                'module' => 'time',
                'label' => 'Projects & customers',
                'description' => 'Customers, projects, project activities, and the employee picker '
                    . 'used to choose project admins.',
                'classes' => [
                    self::TIME . 'ProjectAdminAPI',
                    self::TIME . 'CustomerAPI',
                    self::TIME . 'ProjectAPI',
                    self::TIME . 'ProjectActivityAPI',
                    self::TIME . 'CopyProjectActivityAPI',
                ],
            ],
            self::TIMESHEETS => [
                'module' => 'time',
                'label' => 'Timesheets',
                'description' => 'Timesheets, entries, comments and approval history. Entries name the '
                    . 'project and activity, and approval history names the approver.',
                'classes' => [
                    self::TIME . 'MyTimesheetAPI',
                    self::TIME . 'EmployeeTimesheetAPI',
                    self::TIME . 'EmployeeTimesheetListAPI',
                    self::TIME . 'DefaultTimesheetAPI',
                    self::TIME . 'MyTimesheetItemAPI',
                    self::TIME . 'EmployeeTimesheetItemAPI',
                    self::TIME . 'TimesheetActionLogAPI',
                    self::TIME . 'TimesheetCommentAPI',
                ],
            ],
            self::TIME_REPORTS => [
                'module' => 'time',
                'label' => 'Time & attendance reports',
                'description' => 'Project, employee and attendance summary reports. The attendance report '
                    . 'also needs Attendance records; the others need Timesheets.',
                'classes' => [self::TIME . 'TimeReportAPI', self::TIME . 'TimeReportDataAPI'],
            ],
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Which group owns each API class. A class in no group is answered null and
     * is shown on its own.
     *
     * @return array<string,string> API class => group key
     */
    public static function classOwners(): array
    {
        $owners = [];
        foreach (self::all() as $key => $group) {
            foreach ($group['classes'] ?? [] as $apiClass) {
                $owners[$apiClass] = $key;
            }
        }
        return $owners;
    }

    /**
     * @return string[] group keys that are sub-groups
     */
    public static function subGroupKeys(): array
    {
        return array_keys(array_filter(self::all(), static function (array $group): bool {
            return isset($group['parent']);
        }));
    }

    /**
     * Which group owns a PIM screen (attachments, custom fields).
     */
    public static function screenOwner(string $screen): ?string
    {
        foreach (self::all() as $key => $group) {
            if (in_array($screen, $group['screens'] ?? [], true)) {
                return $key;
            }
        }
        return null;
    }
}
