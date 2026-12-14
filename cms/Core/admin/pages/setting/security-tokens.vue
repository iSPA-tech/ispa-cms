<template>
    <div class="max-w-5xl mx-auto space-y-6" data-testid="security-tokens-page">
        <section class="i-box space-y-1">
            <h3 class="m-0 text-sm font-semibold">{{ t('text.security_tokens.page.title') }}</h3>
            <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.page.description') }}</p>
            <p class="m-0 text-sm text-ink-muted" data-testid="security-tokens-browser-note">
                {{ t('text.security_tokens.page.browser_note') }}
            </p>
        </section>

        <i-tabs v-model="activeTab" data-testid="security-tokens-tabs">
            <i-tab-panel key="mine" :tab="t('text.security_tokens.tab.mine')">
                <section class="i-box space-y-3">
                    <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.page.mine_intro') }}</p>
                    <token-list mode="mine" />
                </section>
            </i-tab-panel>
            <template v-if="webmaster">
                <i-tab-panel key="all" :tab="t('text.security_tokens.tab.all')">
                    <section v-if="activeTab === 'all'" class="i-box space-y-3">
                        <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.page.all_intro') }}</p>
                        <token-list mode="all" :initial-filters="initialFilters" />
                    </section>
                </i-tab-panel>
                <i-tab-panel key="lifetime" :tab="t('text.security_tokens.tab.lifetime')">
                    <section v-if="activeTab === 'lifetime'" class="i-box">
                        <token-settings-form section="lifetime" />
                    </section>
                </i-tab-panel>
                <i-tab-panel key="cleanup" :tab="t('text.security_tokens.tab.cleanup')">
                    <div v-if="activeTab === 'cleanup'" class="space-y-4">
                        <section class="i-box">
                            <token-settings-form section="cleanup" />
                        </section>
                        <section class="i-box space-y-3" data-testid="revoke-section">
                            <h4 class="m-0 text-sm font-semibold">{{ t('text.security_tokens.page.revoke_title') }}</h4>
                            <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.page.revoke_intro') }}</p>
                            <i-alert v-if="doneNotice" variant="success" show-icon dismissible :message="doneNotice" data-testid="revoke-done" @close="doneNotice = ''" />
                            <div class="flex flex-wrap items-start gap-3">
                                <revoke-all-dialog v-for="a in AUDIENCES" :key="a" scope="audience" :audience="a" @done="onDone" />
                                <revoke-all-dialog scope="all" @done="onDone" />
                            </div>
                        </section>
                    </div>
                </i-tab-panel>
                <i-tab-panel key="mcp" :tab="t('text.security_tokens.tab.mcp')">
                    <mcp-token-section v-if="activeTab === 'mcp'" />
                </i-tab-panel>
            </template>
        </i-tabs>
    </div>
</template>

<script setup>
/**
 * "Sessions and tokens" (Settings > System). Five tabs: My devices (every operator: the API tokens of their own account),
 * All tokens, Lifetime settings, Cleanup and AI agents (MCP) (Webmaster only). Browser sessions are not listed, only API tokens; the page
 * says so. The step-up grant held in memory is dropped when the page closes.
 */
import { computed, defineComponent, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { isWebmaster } from '@/hooks/useCan'
import { AUDIENCES, dropGrant } from '@/libs/securityTokens'
import McpTokenSection from '../../components/security/mcp-token-section.vue'
import RevokeAllDialog from '../../components/security/revoke-all-dialog.vue'
import TokenList from '../../components/security/token-list.vue'
import TokenSettingsForm from '../../components/security/token-settings-form.vue'

defineComponent({ name: 'SettingSecurityTokens' })

const { t } = useI18n()
const webmaster = computed(() => isWebmaster())
const route = useRoute()
/** Tab and filters asked for in the URL (the my-tasks warnings link here); Webmaster tabs only for a Webmaster. */
const requestedTab = String(route?.query?.tab ?? '')
const activeTab = ref(['all', 'lifetime', 'cleanup', 'mcp'].includes(requestedTab) && isWebmaster() ? requestedTab : 'mine')
const initialFilters = { never: route?.query?.never === '1', legacy: route?.query?.legacy === '1' }
const doneNotice = ref('')

const onDone = (e) => {
    doneNotice.value = t('text.security_tokens.list.revoked_others', { count: e?.revoked ?? 0 })
}

onBeforeUnmount(dropGrant)
</script>
