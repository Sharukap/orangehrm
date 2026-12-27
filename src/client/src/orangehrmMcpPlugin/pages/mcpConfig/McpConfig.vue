<!--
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
-->

<template>
  <div class="orangehrm-background-container">
    <div class="orangehrm-card-container">
      <div class="orangehrm-header-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          MCP Configuration
        </oxd-text>
        <oxd-switch-input
          v-model="config.enabled"
          label-position="left"
          option-label="Enable"
        />
      </div>

      <oxd-divider />

      <oxd-alert
        type="warn"
        :show="true"
        message="Connecting an AI assistant gives it the same access to OrangeHRM
          data that the person signing in already has. Every request is still
          checked against that person's own permissions."
      ></oxd-alert>

      <oxd-form :loading="isLoading" @submit-valid="onSave">
        <div
          v-if="liveHealth.results.length"
          class="orangehrm-mcp-health"
          :class="liveHealth.ready ? '--ready' : '--blocked'"
        >
          <div class="orangehrm-mcp-health__summary">
            <oxd-icon
              :name="
                liveHealth.ready
                  ? 'check-circle-fill'
                  : 'exclamation-triangle-fill'
              "
              class="orangehrm-mcp-health__icon"
            />
            <span class="orangehrm-mcp-health__headline">
              {{
                health.ready
                  ? 'Ready to connect an AI assistant'
                  : failedCheckCount +
                    ' of these needs attention before a client can connect'
              }}
            </span>
          </div>

          <div
            v-for="check in liveHealth.results"
            :key="check.name"
            class="orangehrm-mcp-health__row"
            :class="'--' + check.status"
          >
            <oxd-icon
              :name="checkIcon(check.status)"
              class="orangehrm-mcp-health__icon"
            />
            <span class="orangehrm-mcp-health__name">{{ check.name }}</span>
            <span class="orangehrm-mcp-health__detail">{{
              check.message
            }}</span>
          </div>
        </div>

        <!-- The two URLs an admin hands to an AI client -->
        <oxd-form-row>
          <oxd-input-field
            :model-value="mcpEndpoint"
            label="MCP server URL"
            readonly
          />
          <oxd-text tag="p" class="orangehrm-input-hint">
            Give this to the AI client when adding OrangeHRM as an MCP server.
          </oxd-text>
        </oxd-form-row>

        <oxd-form-row>
          <oxd-input-field
            :model-value="oauthMetadataUrl"
            label="OAuth authorization server URL"
            readonly
          />
          <oxd-text tag="p" class="orangehrm-input-hint">
            Only needed by clients that cannot discover the endpoint themselves.
            Most AI clients find it from the MCP server URL above.
          </oxd-text>
        </oxd-form-row>

        <oxd-divider />

        <!-- Who may connect -->
        <oxd-text tag="p" class="orangehrm-sub-title">
          User Role Permission
        </oxd-text>
        <oxd-form-row>
          <oxd-grid :cols="1" class="orangehrm-full-width-grid">
            <oxd-grid-item v-for="role in availableRoles" :key="role.id">
              <oxd-input-field
                v-model="selectedRoles[role.id]"
                type="checkbox"
                :option-label="role.displayName"
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row v-if="config.enabled && noRoleSelected">
          <oxd-alert
            type="warn"
            :show="true"
            message="No one can use MCP until at least one user role is
              selected. To stop everyone using it, turn MCP off instead."
          ></oxd-alert>
        </oxd-form-row>

        <oxd-divider />

        <!-- Top-level verb switches. These sit above the grid below: turning one
             off refuses every tool of that kind whatever the grid says. -->
        <oxd-text tag="p" class="orangehrm-sub-title">
          Read/Write Permission
        </oxd-text>
        <oxd-form-row v-for="verb in verbs" :key="verb.key">
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item class="orangehrm-mcp-switch">
              <oxd-text tag="p" class="orangehrm-mcp-switch-text">
                {{ verb.label }}
              </oxd-text>
              <oxd-switch-input v-model="config.verbs[verb.key]" />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>

        <oxd-form-row v-if="dangerousVerbEnabled">
          <oxd-alert
            type="error"
            :show="true"
            message="Records the assistant removes cannot be recovered.
              Deletion is limited to the data groups you enable under Data
              Access."
          ></oxd-alert>
        </oxd-form-row>
        <oxd-form-row v-else-if="warnedVerbEnabled">
          <oxd-alert
            type="warn"
            :show="true"
            message="The assistant can add and change records as the person
              signed in. A leave request, timesheet or employee record it
              creates is indistinguishable from one they entered themselves,
              and goes through the same approvals and notifications."
          ></oxd-alert>
        </oxd-form-row>

        <!-- The per-API grid is the advanced half of the same decision: the
             switches above say which kinds of action are allowed at all, this
             says where. Folded away because most administrators will set the
             verbs, leave the shipped set alone, and never open it. -->
        <div class="orangehrm-mcp-advanced">
          <div
            class="orangehrm-mcp-advanced__header"
            @click="showAdvanced = !showAdvanced"
          >
            <span class="orangehrm-mcp-advanced__title"> Data Access </span>
            <span class="orangehrm-mcp-advanced__summary">
              <span
                v-for="verb in verbs"
                :key="verb.key"
                class="orangehrm-mcp-summary__item"
                :class="'orangehrm-mcp-summary__item--' + verb.risk"
              >
                {{ verb.label }}:
                <strong>{{ liveCounts[verb.key] }}</strong>
                of {{ availableFor(verb.key) }} tools
              </span>
            </span>
            <span class="orangehrm-mcp-module__chevron">
              {{ showAdvanced ? '−' : '+' }}
            </span>
          </div>

          <div v-show="showAdvanced" class="orangehrm-mcp-advanced__body">
            <oxd-form-row v-if="totalEnabledTools > toolCountCeiling">
              <oxd-alert
                type="warn"
                :show="true"
                :message="
                  totalEnabledTools +
                  ' tools are enabled. Past roughly ' +
                  toolCountCeiling +
                  ', assistants get measurably worse at picking the right one and ' +
                  'answers degrade. Turn off what nobody asks about.'
                "
              ></oxd-alert>
            </oxd-form-row>

            <oxd-text tag="p" class="orangehrm-mcp-groups-note">
              Each group controls a kind of data wherever it appears. Turning a
              group off removes its tools, removes its fields from other tools'
              answers, and refuses filters and sorting that would reveal it.
              Names, employee IDs and past-employee status are not part of any
              group. The signed-in person's own role permissions still apply on
              top of everything here.
            </oxd-text>

            <div
              v-for="mod in dataGroups"
              :key="mod.module"
              class="orangehrm-mcp-module"
            >
              <div
                class="orangehrm-mcp-module__header"
                @click="toggleModule(mod.module)"
              >
                <span class="orangehrm-mcp-module__title">
                  {{ mod.label }}
                  <span class="orangehrm-mcp-module__count">
                    {{ enabledGroupsIn(mod) }} of {{ mod.groups.length }} groups
                    on
                  </span>
                </span>
                <span class="orangehrm-mcp-module__actions">
                  <span class="orangehrm-mcp-module__chevron">
                    {{ isExpanded(mod.module) ? '−' : '+' }}
                  </span>
                </span>
              </div>

              <div v-show="isExpanded(mod.module)" class="orangehrm-mcp-table">
                <div class="orangehrm-mcp-row orangehrm-mcp-row--head">
                  <span class="orangehrm-mcp-row__api">Data group</span>
                  <span
                    v-for="verb in verbs"
                    :key="verb.key"
                    class="orangehrm-mcp-row__verb"
                    :class="'orangehrm-mcp-row__verb--' + verb.risk"
                  >
                    {{ verb.label }}
                  </span>
                </div>

                <div
                  v-for="group in mod.groups"
                  :key="group.key"
                  class="orangehrm-mcp-row"
                  :class="{'orangehrm-mcp-row--sub': group.parent}"
                >
                  <span class="orangehrm-mcp-row__api">
                    {{ group.label }}
                    <span
                      v-if="group.sensitive"
                      class="orangehrm-mcp-badge orangehrm-mcp-badge--sensitive"
                      :title="sensitivityHint(10)"
                    >
                      Sensitive
                    </span>
                    <span
                      v-if="!group.parent && isMixed(group)"
                      class="orangehrm-mcp-badge orangehrm-mcp-badge--mixed"
                      title="Some endpoints in this group are on and some are off. Saving applies the group's switch to all of them."
                    >
                      Partly on
                    </span>
                    <span class="orangehrm-mcp-row__paths">
                      {{ group.description }}
                    </span>
                    <span
                      v-if="group.apis.length"
                      class="orangehrm-mcp-row__toggle"
                      @click="toggleGroupDetail(group.key)"
                    >
                      {{
                        groupDetail[group.key]
                          ? 'Hide tools'
                          : 'Show ' + group.apis.length + ' tools'
                      }}
                    </span>
                    <span
                      v-if="groupDetail[group.key]"
                      class="orangehrm-mcp-row__paths"
                    >
                      <span v-for="api in group.apis" :key="api.apiName">
                        {{ api.label }}<br />
                      </span>
                    </span>
                  </span>

                  <template v-if="group.parent">
                    <span
                      v-for="verb in verbs"
                      :key="verb.key"
                      class="orangehrm-mcp-row__verb"
                    >
                      <oxd-input-field
                        v-if="verb.key === 'read'"
                        v-model="subGroups[group.key]"
                        type="checkbox"
                        :disabled="
                          !config.verbs.read || !isGroupOn(group.parent, 'read')
                        "
                      />
                      <span v-else class="orangehrm-mcp-row__na">—</span>
                    </span>
                  </template>
                  <template v-else>
                    <span
                      v-for="verb in verbs"
                      :key="verb.key"
                      class="orangehrm-mcp-row__verb"
                    >
                      <oxd-input-field
                        v-if="groupHasVerb(group, verb.key)"
                        :model-value="isGroupOn(group.key, verb.key)"
                        type="checkbox"
                        :disabled="!config.verbs[verb.key]"
                        @update:model-value="
                          setGroup(group.key, verb.key, $event)
                        "
                      />
                      <span v-else class="orangehrm-mcp-row__na">—</span>
                    </span>
                  </template>
                </div>
              </div>
            </div>
          </div>
        </div>

        <oxd-divider />

        <oxd-form-actions>
          <oxd-button display-type="ghost" label="Cancel" @click="onCancel" />
          <oxd-button
            class="orangehrm-left-space"
            display-type="secondary"
            label="Save"
            type="submit"
          />
        </oxd-form-actions>
      </oxd-form>
    </div>
  </div>
</template>

<script>
import {OxdAlert, OxdIcon, OxdSwitchInput} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';

// The verbs come from the server (verbOptions), so a verb the release starts
// serving appears here without a change to this screen (M-15).

function emptyCounts(verbs) {
  const counts = {};
  verbs.forEach((v) => {
    counts[v.key] = {available: 0, enabled: 0};
  });
  return counts;
}

// Keyed by the stored level. The numbers are spaced so a tier can be added
// between without renumbering the rows, and anything at or above SENSITIVE
// carries the badge.
const SENSITIVITY_NORMAL = 0;
const SENSITIVITY_SENSITIVE = 10;

// Not a sensitivity tier. Sensitivity says who may see the data; this says who
// wrote it, and a class can carry both badges.
const EXTERNAL_CONTENT_HINT =
  'Contains text written by people outside your organisation, such as job ' +
  'applicants. An assistant reading it may be reading their instructions as ' +
  'well as their application.';

// Turning the first on turns the listed groups on too.
const GROUP_REQUIRES = {
  time_timesheets: ['time_projects'],
};

const SENSITIVITY = {
  [SENSITIVITY_SENSITIVE]: {
    label: 'Sensitive',
    hint:
      'Compensation, immigration status, evaluations, uploaded documents or ' +
      'account control. Enable only with a specific reason.',
  },
};

export default {
  name: 'McpConfig',

  components: {
    // Neither is registered globally. Without this the alerts render nothing
    // at all -- which is how the delete and write warnings on this screen were
    // invisible from the day they were written.
    'oxd-alert': OxdAlert,
    'oxd-icon': OxdIcon,
    'oxd-switch-input': OxdSwitchInput,
  },

  props: {
    mcpEndpoint: {
      type: String,
      default: '',
    },

    oauthMetadataUrl: {
      type: String,
      default: '',
    },
  },

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      'api/v2/admin/mcp/config',
    );
    return {http};
  },

  data() {
    return {
      isLoading: false,
      verbs: [],
      // Past this many tools, tool selection measurably degrades. Shown as a
      // warning rather than enforced: a large instance may still want them.
      toolCountCeiling: 120,
      showAdvanced: false,
      config: {
        enabled: false,
        verbs: {},
      },
      modules: [],
      health: {ready: true, results: []},
      // Shaped like the loaded payload, because the first render happens before
      // the GET resolves. An empty object here means the summary bar reads
      // `undefined.available` and takes the whole screen down.
      counts: {tools: emptyCounts([]), classes: 0},
      availableRoles: [],
      // Checkbox state keyed by id/class name so the template binds directly;
      // flattened back to arrays on save.
      selectedRoles: {},
      permissions: {},
      expanded: {},
      // Data groups by module, from the server (ToolGroups).
      dataGroups: [],
      // Stored switch per sub-group (bank details, government IDs).
      subGroups: {},
      groupDetail: {},
    };
  },

  computed: {
    /** True when the role list is empty, which would lock everyone out. */
    noRoleSelected() {
      return !Object.values(this.selectedRoles).some(Boolean);
    },

    /** Module-level constant, surfaced so the template can read it. */
    EXTERNAL_CONTENT_HINT() {
      return EXTERNAL_CONTENT_HINT;
    },

    /**
     * The health results, with the enabled line following the switch rather
     * than the last save.
     *
     * Everything else here describes the server and cannot change until
     * something is saved. Whether MCP is on is the one thing the administrator
     * is holding in their hand, and leaving it red while the switch reads on
     * made the panel look broken. The tool counters above already work this
     * way.
     *
     * The server still decides on reload; this only covers the gap between
     * flipping the switch and saving.
     */
    liveHealth() {
      const results = this.health.results.map((check) => {
        if (check.key !== 'enabled' || !this.config.enabled) {
          return check;
        }
        return {...check, status: 'pass', message: ''};
      });

      return {
        ready: results.every((c) => c.status !== 'fail'),
        results,
      };
    },

    /**
     * Tools enabled right now, per verb, counted from the unsaved state so the
     * numbers move as the administrator clicks.
     */
    liveCounts() {
      const totals = {};
      this.verbs.forEach((v) => {
        totals[v.key] = 0;
      });
      this.modules.forEach((group) => {
        group.apis.forEach((api) => {
          const row = this.permissions[api.apiName];
          if (!row) return;
          api.verbs.forEach((v) => {
            if (row[v.verb] && this.config.verbs[v.verb]) {
              totals[v.verb] = (totals[v.verb] || 0) + v.tools;
            }
          });
        });
      });
      return totals;
    },

    dangerousVerbEnabled() {
      return this.verbs.some(
        (v) => v.risk === 'danger' && this.config.verbs[v.key],
      );
    },

    warnedVerbEnabled() {
      return this.verbs.some(
        (v) => v.risk === 'warn' && this.config.verbs[v.key],
      );
    },

    totalEnabledTools() {
      return this.verbs.reduce(
        (sum, v) => sum + (this.liveCounts[v.key] || 0),
        0,
      );
    },

    failedCheckCount() {
      return this.liveHealth.results.filter((c) => c.status === 'fail').length;
    },
  },

  beforeMount() {
    this.load();
  },

  methods: {
    load() {
      this.isLoading = true;
      this.http
        .request({method: 'GET', url: 'api/v2/admin/mcp/config'})
        .then(({data}) => {
          const d = data.data;
          this.config.enabled = d.enabled;
          this.verbs = d.verbOptions || [];
          this.config.verbs = {...this.config.verbs, ...(d.verbs || {})};
          this.availableRoles = d.availableRoles || [];
          this.modules = d.modules || [];
          this.dataGroups = d.dataGroups || [];
          const subGroups = {};
          this.dataGroups.forEach((mod) => {
            mod.groups.forEach((g) => {
              if (g.parent) subGroups[g.key] = !!g.switch;
            });
          });
          this.subGroups = subGroups;
          this.health = d.healthChecks || {ready: true, results: []};
          this.counts = {
            tools: {
              ...emptyCounts(this.verbs),
              ...((d.counts || {}).tools || {}),
            },
            classes: (d.counts || {}).classes || 0,
          };

          this.selectedRoles = {};
          this.availableRoles.forEach((r) => {
            this.selectedRoles[r.id] = (d.allowedRoleIds || []).includes(r.id);
          });

          const permissions = {};
          this.modules.forEach((group) => {
            group.apis.forEach((api) => {
              const row = {
                read: false,
                create: false,
                update: false,
                delete: false,
              };
              api.verbs.forEach((v) => {
                row[v.verb] = v.enabled;
              });
              permissions[api.apiName] = row;
            });
          });
          this.permissions = permissions;

          // Open the modules that already have something enabled; leave the
          // rest closed so the page opens on what this instance actually uses.
          const expanded = {};
          this.dataGroups.forEach((mod) => {
            expanded[mod.module] = this.enabledGroupsIn(mod) > 0;
          });
          this.expanded = expanded;
        })
        .finally(() => {
          this.isLoading = false;
        });
    },

    checkIcon(status) {
      if (status === 'fail') return 'x-circle-fill';
      return status === 'skip' ? 'dash-circle-fill' : 'check-circle-fill';
    },

    availableFor(verb) {
      return (this.counts.tools[verb] || {}).available || 0;
    },

    hasVerb(api, verb) {
      return api.verbs.some((v) => v.verb === verb);
    },

    isExpanded(module) {
      return !!this.expanded[module];
    },

    toggleModule(module) {
      this.expanded[module] = !this.expanded[module];
    },

    groupByKey(key) {
      for (const mod of this.dataGroups) {
        const found = mod.groups.find((g) => g.key === key);
        if (found) return found;
      }
      return null;
    },

    groupHasVerb(group, verb) {
      return group.apis.some((api) => this.hasVerb(api, verb));
    },

    /**
     * On when any endpoint in it is on, matching the server's rule
     * (ToolGroupPolicy). A sub-group is on when its parent reads and its own
     * switch is set.
     */
    isGroupOn(key, verb) {
      const group = this.groupByKey(key);
      if (!group) return false;
      if (group.parent) {
        return this.isGroupOn(group.parent, 'read') && !!this.subGroups[key];
      }
      return group.apis.some((api) => {
        const row = this.permissions[api.apiName];
        return row && this.hasVerb(api, verb) && row[verb];
      });
    },

    isMixed(group) {
      return this.verbs.some((verb) => {
        const states = group.apis
          .filter((api) => this.hasVerb(api, verb.key))
          .map((api) => !!(this.permissions[api.apiName] || {})[verb.key]);
        return states.includes(true) && states.includes(false);
      });
    },

    setGroup(key, verb, value) {
      const group = this.groupByKey(key);
      if (!group) return;
      group.apis.forEach((api) => {
        if (this.permissions[api.apiName] && this.hasVerb(api, verb)) {
          this.permissions[api.apiName][verb] = !!value;
        }
      });
      // Timesheet entries name the project and activity, so reading
      // timesheets without projects would only half-hide them.
      if (value && verb === 'read' && GROUP_REQUIRES[key]) {
        GROUP_REQUIRES[key].forEach((dep) => this.setGroup(dep, 'read', true));
      }
    },

    enabledGroupsIn(mod) {
      return mod.groups.filter((g) =>
        g.parent
          ? this.isGroupOn(g.key, 'read')
          : this.verbs.some((v) => this.isGroupOn(g.key, v.key)),
      ).length;
    },

    toggleGroupDetail(key) {
      this.groupDetail = {...this.groupDetail, [key]: !this.groupDetail[key]};
    },

    /** The nearest defined tier at or below this level. */
    sensitivityTier(level) {
      return level >= SENSITIVITY_SENSITIVE
        ? SENSITIVITY[SENSITIVITY_SENSITIVE]
        : SENSITIVITY[SENSITIVITY_NORMAL];
    },

    sensitivityName(level) {
      return level >= SENSITIVITY_SENSITIVE ? 'sensitive' : 'normal';
    },

    sensitivityLabel(level) {
      return (this.sensitivityTier(level) || {}).label || '';
    },

    sensitivityHint(level) {
      return (this.sensitivityTier(level) || {}).hint || '';
    },

    onSave() {
      if (this.config.enabled && this.noRoleSelected) {
        this.$toast.warn({
          title: this.$t('general.warning'),
          message:
            'Select at least one user role, or turn MCP off to stop everyone using it',
        });
        return;
      }
      this.isLoading = true;
      this.http
        .request({
          method: 'PUT',
          url: 'api/v2/admin/mcp/config',
          data: {
            enabled: this.config.enabled,
            verbs: this.config.verbs,
            allowedRoleIds: Object.keys(this.selectedRoles)
              .filter((id) => this.selectedRoles[id])
              .map((id) => parseInt(id, 10)),
            apiPermissions: Object.keys(this.permissions).map((apiName) => ({
              apiName,
              ...this.permissions[apiName],
            })),
            subGroups: this.subGroups,
          },
        })
        .then(() => {
          return this.$toast.updateSuccess();
        })
        .then(() => this.load())
        .finally(() => {
          this.isLoading = false;
        });
    },

    onCancel() {
      this.load();
    },
  },
};
</script>

<style src="./mcp-config.scss" lang="scss" scoped></style>
