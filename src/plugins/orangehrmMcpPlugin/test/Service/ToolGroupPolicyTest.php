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

namespace OrangeHRM\Tests\Mcp\Service;

use OrangeHRM\Mcp\JsonRpc\EnvelopeException;
use OrangeHRM\Mcp\Service\McpApiPermissionService;
use OrangeHRM\Mcp\Service\ToolGroupPolicy;
use OrangeHRM\Mcp\Tool\Rest\GenericTool;
use OrangeHRM\Mcp\Tool\Rest\RestRoute;
use OrangeHRM\Mcp\Tool\ToolGroups;
use PHPUnit\Framework\TestCase;

/**
 * @group Mcp
 * @group Service
 */
class ToolGroupPolicyTest extends TestCase
{
    private const EMPLOYEE_API = 'OrangeHRM\\Pim\\Api\\EmployeeAPI';
    private const SUPERVISOR_API = 'OrangeHRM\\Pim\\Api\\EmployeeSupervisorAPI';
    private const SALARY_API = 'OrangeHRM\\Pim\\Api\\EmployeeSalaryComponentAPI';
    private const PERSONAL_API = 'OrangeHRM\\Pim\\Api\\EmployeePersonalDetailAPI';
    private const ATTACHMENT_API = 'OrangeHRM\\Pim\\Api\\EmployeeAttachmentAPI';
    private const CUSTOM_FIELD_API = 'OrangeHRM\\Pim\\Api\\EmployeeCustomFieldAPI';
    private const REPORT_API = 'OrangeHRM\\Pim\\Api\\PimReportAPI';
    private const REPORT_DATA_API = 'OrangeHRM\\Pim\\Api\\PimReportDataAPI';
    private const LEAVE_REQUEST_API = 'OrangeHRM\\Leave\\Api\\EmployeeLeaveRequestAPI';

    /**
     * @param string[] $readable API classes with read on
     * @param array<string,bool> $subGroups stored sub-group switches
     * @param array<int,string> $customFieldScreens
     */
    private function policy(array $readable, array $subGroups = [], array $customFieldScreens = []): ToolGroupPolicy
    {
        $rows = [];
        foreach ($readable as $apiClass) {
            $rows[$apiClass] = ['read' => true, 'create' => false, 'update' => false, 'delete' => false];
        }
        $permissions = new class ($rows) extends McpApiPermissionService {
            private array $rows;

            public function __construct(array $rows)
            {
                $this->rows = $rows;
            }

            public function getPermissionMap(): array
            {
                return $this->rows;
            }
        };

        return new class ($permissions, $subGroups, $customFieldScreens) extends ToolGroupPolicy {
            private array $subGroups;
            private array $screens;

            public function __construct(McpApiPermissionService $permissions, array $subGroups, array $screens)
            {
                parent::__construct($permissions);
                $this->subGroups = $subGroups;
                $this->screens = $screens;
            }

            public function getSubGroupSwitch(string $key): bool
            {
                return $this->subGroups[$key] ?? false;
            }

            protected function getCustomFieldScreens(): array
            {
                return $this->screens;
            }
        };
    }

    private function tool(string $apiClass, string $path = '/api/v2/pim/employees'): GenericTool
    {
        return new GenericTool(new RestRoute('GET', $path, $apiClass, []));
    }

    public function testSupervisorsAreRemovedFromEmployeeRecordsWhenReportingIsOff(): void
    {
        $policy = $this->policy([self::EMPLOYEE_API]);
        $payload = ['data' => [
            ['empNumber' => 1, 'firstName' => 'A', 'supervisors' => [['empNumber' => 2]], 'jobTitle' => ['id' => 1]],
        ]];

        $out = $policy->filterPayload($this->tool(self::EMPLOYEE_API), $payload);

        $this->assertArrayNotHasKey('supervisors', $out['data'][0]);
        $this->assertArrayNotHasKey('jobTitle', $out['data'][0]);
        $this->assertSame('A', $out['data'][0]['firstName']);
    }

    public function testSupervisorsStayWhenReportingIsOn(): void
    {
        $policy = $this->policy([self::EMPLOYEE_API, self::SUPERVISOR_API]);
        $payload = ['data' => ['empNumber' => 1, 'supervisors' => [['empNumber' => 2]]]];

        $out = $policy->filterPayload($this->tool(self::EMPLOYEE_API), $payload);

        $this->assertArrayHasKey('supervisors', $out['data']);
    }

    public function testIdentityAndPastEmployeeStatusAreNeverStripped(): void
    {
        $policy = $this->policy([self::EMPLOYEE_API]);
        $payload = ['data' => ['empNumber' => 1, 'employeeId' => '0001', 'terminationId' => 7]];

        $out = $policy->filterPayload($this->tool(self::EMPLOYEE_API), $payload);

        $this->assertSame($payload, $out);
    }

    public function testSupervisorFilterIsRefusedWhenReportingIsOff(): void
    {
        $this->expectException(EnvelopeException::class);
        $this->policy([self::EMPLOYEE_API])
            ->assertArguments($this->tool(self::EMPLOYEE_API), ['supervisorEmpNumbers' => [2]]);
    }

    public function testSupervisorSortIsRefusedWhenReportingIsOff(): void
    {
        $this->expectException(EnvelopeException::class);
        $this->policy([self::EMPLOYEE_API])
            ->assertArguments($this->tool(self::EMPLOYEE_API), ['sortField' => 'supervisor.firstName']);
    }

    public function testJobFilterIsRefusedOnAnyToolWhenJobIsOff(): void
    {
        $this->expectException(EnvelopeException::class);
        $this->policy([self::LEAVE_REQUEST_API])
            ->assertArguments($this->tool(self::LEAVE_REQUEST_API, '/api/v2/leave/employees/leave-requests'), [
                'subunitId' => 3,
            ]);
    }

    public function testOrdinaryArgumentsPass(): void
    {
        $this->policy([self::EMPLOYEE_API])
            ->assertArguments($this->tool(self::EMPLOYEE_API), ['nameOrId' => 'Ann', 'sortField' => 'employee.lastName']);
        $this->addToAssertionCount(1);
    }

    public function testBankDetailsNeedTheirOwnSwitch(): void
    {
        $payload = ['data' => [['amount' => '100', 'directDebit' => ['account' => '123']]]];
        $tool = $this->tool(self::SALARY_API);

        $off = $this->policy([self::SALARY_API])->filterPayload($tool, $payload);
        $on = $this->policy([self::SALARY_API], [ToolGroups::BANKING => true])->filterPayload($tool, $payload);

        $this->assertArrayNotHasKey('directDebit', $off['data'][0]);
        $this->assertSame('100', $off['data'][0]['amount']);
        $this->assertArrayHasKey('directDebit', $on['data'][0]);
    }

    public function testSubGroupIsOffWhileItsParentIsOff(): void
    {
        $policy = $this->policy([], [ToolGroups::BANKING => true]);

        $this->assertFalse($policy->isGroupOn(ToolGroups::BANKING));
    }

    public function testGovernmentIdsAreRemovedFromPersonalDetailsByDefault(): void
    {
        $payload = ['data' => ['birthday' => '1990-01-01', 'ssnNumber' => '123-45-6789', 'sinNumber' => '1']];

        $out = $this->policy([self::PERSONAL_API])->filterPayload($this->tool(self::PERSONAL_API), $payload);

        $this->assertSame(['birthday' => '1990-01-01'], $out['data']);
    }

    public function testAttachmentScreenOfAGroupThatIsOffIsRefused(): void
    {
        $this->expectException(EnvelopeException::class);
        $this->policy([self::ATTACHMENT_API, self::PERSONAL_API])
            ->assertArguments($this->tool(self::ATTACHMENT_API), ['empNumber' => 1, 'screen' => 'salary']);
    }

    public function testAttachmentScreenOfAGroupThatIsOnPasses(): void
    {
        $this->policy([self::ATTACHMENT_API, self::PERSONAL_API])
            ->assertArguments($this->tool(self::ATTACHMENT_API), ['empNumber' => 1, 'screen' => 'personal']);
        $this->addToAssertionCount(1);
    }

    public function testCustomFieldValuesFollowTheirScreen(): void
    {
        $payload = [
            'data' => ['custom1' => 'blue', 'custom2' => 'secret'],
            'meta' => ['fields' => [['id' => 1, 'screen' => 'personal'], ['id' => 2, 'screen' => 'salary']]],
        ];

        $out = $this->policy([self::CUSTOM_FIELD_API, self::PERSONAL_API])
            ->filterPayload($this->tool(self::CUSTOM_FIELD_API), $payload);

        $this->assertSame(['custom1' => 'blue'], $out['data']);
        $this->assertCount(1, $out['meta']['fields']);
    }

    public function testReportColumnsOfGroupsThatAreOffAreStripped(): void
    {
        $payload = ['data' => [[
            'empNumber' => 1,
            'employeeFirstname' => 'A',
            'salAmount' => '5000',
            'supervisorFirstName' => 'B',
            'customField1' => 'x',
            'customField2' => 'y',
        ]]];

        $out = $this->policy([self::REPORT_DATA_API, self::SALARY_API], [], [1 => 'salary', 2 => 'personal'])
            ->filterPayload($this->tool(self::REPORT_DATA_API, '/api/v2/pim/reports/data'), $payload);

        $this->assertSame(
            ['empNumber' => 1, 'employeeFirstname' => 'A', 'salAmount' => '5000', 'customField1' => 'x'],
            $out['data'][0]
        );
    }

    public function testReportHeadersMatchTheStrippedColumns(): void
    {
        $payload = [
            'data' => ['headers' => [
                ['name' => 'First Name', 'prop' => 'employeeFirstname'],
                ['name' => 'Salary', 'children' => [
                    ['name' => 'Amount', 'prop' => 'salAmount'],
                    ['name' => 'Account', 'prop' => 'ddAccountNumber'],
                ]],
                ['name' => 'Supervisors', 'children' => [['name' => 'First', 'prop' => 'supervisorFirstName']]],
            ]],
            'meta' => ['headers' => ['columnCount' => 4]],
        ];

        $out = $this->policy([self::REPORT_API, self::SALARY_API])
            ->filterPayload($this->tool(self::REPORT_API, '/api/v2/pim/reports'), $payload);

        $this->assertSame([
            ['name' => 'First Name', 'prop' => 'employeeFirstname'],
            ['name' => 'Salary', 'children' => [['name' => 'Amount', 'prop' => 'salAmount']]],
        ], $out['data']['headers']);
        $this->assertSame(2, $out['meta']['headers']['columnCount']);
    }

    public function testLatestCommentIsRemovedFromLeaveRequestsWhenCommentsAreOff(): void
    {
        $payload = ['data' => [['id' => 1, 'lastComment' => ['comment' => 'see me'], 'leaveBalances' => []]]];

        $out = $this->policy([self::LEAVE_REQUEST_API])
            ->filterPayload($this->tool(self::LEAVE_REQUEST_API, '/api/v2/leave/employees/leave-requests'), $payload);

        $this->assertSame([['id' => 1]], $out['data']);
    }

    public function testInputSchemaDropsFiltersOfGroupsThatAreOff(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['nameOrId' => [], 'supervisorEmpNumbers' => [], 'jobTitleId' => []],
            'required' => ['jobTitleId'],
        ];

        $out = $this->policy([self::EMPLOYEE_API])->filterInputSchema($schema);

        $this->assertSame(['nameOrId' => []], $out['properties']);
        $this->assertArrayNotHasKey('required', $out);
    }

    public function testEveryGroupKeyAndParentIsDefined(): void
    {
        foreach (ToolGroups::all() as $key => $group) {
            $this->assertNotEmpty($group['label'], $key);
            if (isset($group['parent'])) {
                $this->assertNotNull(ToolGroups::get($group['parent']), $key);
                $this->assertEmpty($group['classes'] ?? [], 'A sub-group owns no classes: ' . $key);
                $this->assertTrue(!empty($group['sensitive']), 'Sub-groups exist for sensitive fields: ' . $key);
            }
        }
    }

    public function testNoClassBelongsToTwoGroups(): void
    {
        $seen = [];
        foreach (ToolGroups::all() as $key => $group) {
            foreach ($group['classes'] ?? [] as $apiClass) {
                $this->assertArrayNotHasKey($apiClass, $seen, $apiClass . ' is in ' . ($seen[$apiClass] ?? '') . ' and ' . $key);
                $seen[$apiClass] = $key;
            }
        }
    }
}
