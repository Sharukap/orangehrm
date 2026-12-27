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

namespace OrangeHRM\Mcp\Service;

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Entity\CustomField;
use OrangeHRM\Entity\SelectedFilterField;
use OrangeHRM\Mcp\JsonRpc\EnvelopeException;
use OrangeHRM\Mcp\JsonRpc\ErrorCode;
use OrangeHRM\Mcp\Tool\ApiVerb;
use OrangeHRM\Mcp\Tool\ToolGroups;
use OrangeHRM\Mcp\Tool\ToolInterface;
use Throwable;

/**
 * Applies the data groups of ToolGroups to a single tool call.
 *
 * The per-class gate decides which tools exist. This decides what a tool that
 * exists may be asked and may answer, so that turning a group off removes its
 * data everywhere rather than only from its own endpoints:
 *
 *  - before dispatch, refuse parameters, sort fields, attachment screens and
 *    saved PIM reports that belong to a group that is off;
 *  - after dispatch, remove the fields such a group owns from the response.
 *
 * It only ever narrows. It runs after the caller's own RBAC check and never
 * adds anything to a response.
 *
 * A group with classes is on when any of its classes has read enabled -- the
 * screen writes every class of a group together, so this differs from "all"
 * only for rows edited by hand. A sub-group is on when its parent is on and its
 * own switch is on; that switch is stored in hs_hr_config and is off until an
 * administrator turns it on.
 */
class ToolGroupPolicy
{
    use ConfigServiceTrait;
    use EntityManagerHelperTrait;

    public const KEY_GROUP_PREFIX = 'mcp.config.group.';

    private const ATTACHMENT_API = 'OrangeHRM\\Pim\\Api\\EmployeeAttachmentAPI';
    private const CUSTOM_FIELD_API = 'OrangeHRM\\Pim\\Api\\EmployeeCustomFieldAPI';
    private const PIM_REPORT_APIS = [
        'OrangeHRM\\Pim\\Api\\PimReportAPI',
        'OrangeHRM\\Pim\\Api\\PimReportDataAPI',
    ];
    private const TIME_REPORT_APIS = [
        'OrangeHRM\\Time\\Api\\TimeReportAPI',
        'OrangeHRM\\Time\\Api\\TimeReportDataAPI',
    ];

    private McpApiPermissionService $permissions;

    /**
     * @var array<string,bool> resolved group states for this request
     */
    private array $state = [];

    /**
     * @var array<int,string>|null custom field number => screen
     */
    private ?array $customFieldScreens = null;

    public function __construct(?McpApiPermissionService $permissions = null)
    {
        $this->permissions = $permissions ?? new McpApiPermissionService();
    }

    public function isGroupOn(string $key): bool
    {
        if (array_key_exists($key, $this->state)) {
            return $this->state[$key];
        }
        $group = ToolGroups::get($key);
        if ($group === null) {
            return $this->state[$key] = false;
        }

        if (isset($group['parent'])) {
            $on = $this->isGroupOn($group['parent']) && $this->getSubGroupSwitch($key);
        } else {
            $on = false;
            foreach ($group['classes'] ?? [] as $apiClass) {
                if ($this->permissions->isAllowed($apiClass, ApiVerb::READ)) {
                    $on = true;
                    break;
                }
            }
        }
        return $this->state[$key] = $on;
    }

    /**
     * The stored switch alone, without the parent. What the screen shows.
     */
    public function getSubGroupSwitch(string $key): bool
    {
        try {
            $raw = $this->getConfigService()->getConfigDao()->getValue(self::KEY_GROUP_PREFIX . $key);
        } catch (Throwable $e) {
            // Unreadable settings read as off: a sub-group only ever narrows
            // when it is off, so this direction cannot expose anything.
            return false;
        }
        return $raw === '1';
    }

    public function setSubGroupSwitch(string $key, bool $on): void
    {
        $this->getConfigService()->getConfigDao()->setValue(self::KEY_GROUP_PREFIX . $key, $on ? '1' : '0');
        $this->reset();
    }

    public function reset(): void
    {
        $this->state = [];
        $this->permissions->reset();
    }

    /**
     * Refuses a call whose arguments reach a group that is off.
     *
     * @throws EnvelopeException
     */
    public function assertArguments(ToolInterface $tool, array $arguments): void
    {
        $apiClass = ltrim($tool->getApiClass(), '\\');

        foreach (ToolGroups::all() as $key => $group) {
            if ($this->isGroupOn($key)) {
                continue;
            }
            foreach ($group['params'] ?? [] as $param) {
                if ($this->isSupplied($arguments, $param)) {
                    $this->refuse($tool, $key, sprintf('Filtering by `%s` is not available', $param), $param);
                }
            }
            $sortField = $arguments['sortField'] ?? null;
            if (is_string($sortField)) {
                foreach ($group['sortPrefixes'] ?? [] as $prefix) {
                    if (strpos($sortField, $prefix) === 0) {
                        $this->refuse($tool, $key, sprintf('Sorting by `%s` is not available', $sortField), 'sortField');
                    }
                }
            }
        }

        if ($apiClass === self::ATTACHMENT_API || $apiClass === self::CUSTOM_FIELD_API) {
            $screen = $arguments['screen'] ?? null;
            if (is_string($screen) && $screen !== '' && !$this->isScreenOn($screen)) {
                $this->refuse(
                    $tool,
                    (string) ToolGroups::screenOwner($screen),
                    sprintf('The `%s` screen is not available', $screen),
                    'screen'
                );
            }
        }

        if (in_array($apiClass, self::PIM_REPORT_APIS, true)) {
            $this->assertPimReportCriteria($tool, $arguments);
        }

        if (in_array($apiClass, self::TIME_REPORT_APIS, true)) {
            $needs = ($arguments['name'] ?? null) === 'attendance'
                ? ToolGroups::ATTENDANCE_RECORDS
                : ToolGroups::TIMESHEETS;
            if (!$this->isGroupOn($needs)) {
                $this->refuse($tool, $needs, 'This report is not available', 'name');
            }
        }
    }

    /**
     * Removes what groups that are off own from a successful response.
     *
     * @param array<string,mixed> $payload decoded REST body: {data, meta, ...}
     * @return array<string,mixed>
     */
    public function filterPayload(ToolInterface $tool, array $payload): array
    {
        if (!isset($payload['data']) || !is_array($payload['data'])) {
            return $payload;
        }
        $apiClass = ltrim($tool->getApiClass(), '\\');

        $strip = $this->offFieldsFor($apiClass);
        if ($strip !== []) {
            $payload['data'] = $this->mapRecords($payload['data'], static function (array $record) use ($strip): array {
                return array_diff_key($record, array_flip($strip));
            });
        }

        if ($apiClass === self::CUSTOM_FIELD_API) {
            $payload = $this->filterCustomFieldValues($payload);
        }
        if ($apiClass === 'OrangeHRM\\Pim\\Api\\PimReportDataAPI') {
            $aliases = array_flip($this->offReportAliases());
            if ($aliases !== []) {
                $payload['data'] = $this->mapRecords(
                    $payload['data'],
                    static function (array $row) use ($aliases): array {
                        return array_diff_key($row, $aliases);
                    }
                );
            }
        }
        if ($apiClass === 'OrangeHRM\\Pim\\Api\\PimReportAPI' && isset($payload['data']['headers'])) {
            $aliases = array_flip($this->offReportAliases());
            if ($aliases !== [] && is_array($payload['data']['headers'])) {
                $payload['data']['headers'] = $this->filterHeaders($payload['data']['headers'], $aliases);
                if (isset($payload['meta']['headers']) && is_array($payload['meta']['headers'])) {
                    $payload['meta']['headers']['columnCount'] = $this->countColumns($payload['data']['headers']);
                }
            }
        }

        return $payload;
    }

    /**
     * Removes the parameters groups that are off own from a tool's input
     * schema, so tools/list does not advertise a filter that dispatch refuses.
     */
    public function filterInputSchema(array $schema): array
    {
        if (!isset($schema['properties']) || !is_array($schema['properties'])) {
            return $schema;
        }
        $remove = [];
        foreach (ToolGroups::all() as $key => $group) {
            if (!$this->isGroupOn($key)) {
                foreach ($group['params'] ?? [] as $param) {
                    $remove[$param] = true;
                    $remove[$param . '[]'] = true;
                }
            }
        }
        if ($remove === []) {
            return $schema;
        }
        $schema['properties'] = array_diff_key($schema['properties'], $remove);
        if ($schema['properties'] === []) {
            $schema['properties'] = (object) [];
        }
        if (isset($schema['required'])) {
            $schema['required'] = array_values(array_diff($schema['required'], array_keys($remove)));
            if ($schema['required'] === []) {
                unset($schema['required']);
            }
        }
        return $schema;
    }

    /**
     * Fields owned inside this class's records by groups that are off.
     *
     * @return string[]
     */
    public function offFieldsFor(string $apiClass): array
    {
        $fields = [];
        foreach (ToolGroups::all() as $key => $group) {
            if (isset($group['fields'][$apiClass]) && !$this->isGroupOn($key)) {
                array_push($fields, ...$group['fields'][$apiClass]);
            }
        }
        return array_values(array_unique($fields));
    }

    public function isScreenOn(string $screen): bool
    {
        $owner = ToolGroups::screenOwner($screen);
        // A screen no group claims is not offered: a new one arrives off.
        return $owner !== null && $this->isGroupOn($owner);
    }

    /**
     * Report aliases to remove: those owned by groups that are off, plus
     * custom-field columns on screens that are off.
     *
     * @return string[]
     */
    public function offReportAliases(): array
    {
        $aliases = [];
        foreach (ToolGroups::all() as $key => $group) {
            if (!empty($group['reportAliases']) && !$this->isGroupOn($key)) {
                array_push($aliases, ...$group['reportAliases']);
            }
        }
        foreach ($this->getCustomFieldScreens() as $fieldNum => $screen) {
            if (!$this->isScreenOn($screen)) {
                $aliases[] = 'customField' . $fieldNum;
            }
        }
        return $aliases;
    }

    /**
     * @throws EnvelopeException
     */
    private function assertPimReportCriteria(ToolInterface $tool, array $arguments): void
    {
        $reportId = filter_var($arguments['reportId'] ?? null, FILTER_VALIDATE_INT);
        if ($reportId === false || $reportId === null) {
            return;
        }
        $offFilters = [];
        foreach (ToolGroups::all() as $key => $group) {
            if (!$this->isGroupOn($key)) {
                foreach ($group['reportFilters'] ?? [] as $name) {
                    $offFilters[$name] = $key;
                }
            }
        }
        if ($offFilters === []) {
            return;
        }

        $q = $this->createQueryBuilder(SelectedFilterField::class, 'sff')
            ->select('ff.name')
            ->innerJoin('sff.filterField', 'ff')
            ->andWhere('IDENTITY(sff.report) = :reportId')
            ->setParameter('reportId', $reportId);
        foreach ($q->getQuery()->getScalarResult() as $row) {
            $name = $row['name'] ?? null;
            if (is_string($name) && isset($offFilters[$name])) {
                $this->refuse(
                    $tool,
                    $offFilters[$name],
                    'This report filters on data that is not available through MCP on this instance',
                    'reportId'
                );
            }
        }
    }

    /**
     * EmployeeCustomFieldAPI returns `custom1..customN` with the definitions in
     * meta.fields, each naming its screen. Values on a screen that is off go,
     * and so do their definitions.
     */
    private function filterCustomFieldValues(array $payload): array
    {
        $fields = $payload['meta']['fields'] ?? null;
        if (!is_array($fields)) {
            return $payload;
        }
        $kept = [];
        foreach ($fields as $field) {
            $screen = is_array($field) ? ($field['screen'] ?? null) : null;
            $id = is_array($field) ? ($field['id'] ?? null) : null;
            if (is_string($screen) && $this->isScreenOn($screen)) {
                $kept[] = $field;
                continue;
            }
            if ($id !== null) {
                unset($payload['data']['custom' . $id]);
            }
        }
        $payload['meta']['fields'] = $kept;
        return $payload;
    }

    /**
     * Custom field number => the screen it is defined on.
     *
     * @return array<int,string>
     */
    protected function getCustomFieldScreens(): array
    {
        if ($this->customFieldScreens === null) {
            $this->customFieldScreens = [];
            try {
                /** @var CustomField $field */
                foreach ($this->getRepository(CustomField::class)->findAll() as $field) {
                    $this->customFieldScreens[$field->getFieldNum()] = (string) $field->getScreen();
                }
            } catch (Throwable $e) {
                // Unreadable definitions: strip every custom column rather than guess.
                for ($i = 1; $i <= CustomField::MAX_FIELD_NUM; $i++) {
                    $this->customFieldScreens[$i] = '';
                }
            }
        }
        return $this->customFieldScreens;
    }

    private function filterHeaders(array $headers, array $aliases): array
    {
        $out = [];
        foreach ($headers as $header) {
            if (!is_array($header)) {
                continue;
            }
            if (isset($header['children']) && is_array($header['children'])) {
                $header['children'] = $this->filterHeaders($header['children'], $aliases);
                if ($header['children'] === []) {
                    continue;
                }
            } elseif (isset($header['prop']) && isset($aliases[$header['prop']])) {
                continue;
            }
            $out[] = $header;
        }
        return $out;
    }

    private function countColumns(array $headers): int
    {
        $count = 0;
        foreach ($headers as $header) {
            $count += isset($header['children']) && is_array($header['children'])
                ? $this->countColumns($header['children'])
                : 1;
        }
        return $count;
    }

    /**
     * Applies $fn to one record or to each record of a list.
     */
    private function mapRecords(array $data, callable $fn): array
    {
        if ($data === [] || !array_key_exists(0, $data)) {
            return $fn($data);
        }
        return array_map(static function ($record) use ($fn) {
            return is_array($record) ? $fn($record) : $record;
        }, $data);
    }

    private function isSupplied(array $arguments, string $param): bool
    {
        foreach ([$param, $param . '[]'] as $name) {
            if (!array_key_exists($name, $arguments)) {
                continue;
            }
            $value = $arguments[$name];
            if ($value !== null && $value !== '' && $value !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Names the group to turn on, not the data behind the refusal.
     *
     * @throws EnvelopeException
     */
    private function refuse(ToolInterface $tool, string $groupKey, string $message, string $parameter): void
    {
        $label = (ToolGroups::get($groupKey) ?? [])['label'] ?? $groupKey;
        throw new EnvelopeException(
            ErrorCode::INVALID_PARAMS,
            sprintf('%s: the "%s" data group is turned off for MCP on this instance', $message, $label),
            [
                'category' => ErrorCode::CATEGORY_AUTHORIZATION,
                'tool' => $tool->getName(),
                'parameter' => $parameter,
                'group' => $groupKey,
            ]
        );
    }
}
