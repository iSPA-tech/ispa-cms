<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <!-- E-mail wording lives in the e-mail template screen; this tab only points there. -->
    <i-box>
        <a-result :sub-title="$t('text.translate.email_moved')" status="info" class="px-0!">
            <template #extra>
                <i-button
                    v-if="rule('email_template.viewAny')"
                    :to="{ name: 'setting-email-templates' }"
                    as="router-link"
                    variant="primary"
                >
                    <template #icon>
                        <i-icon class="size-3.5" icon="email-outline" />
                    </template>
                    <span>{{ $t('nav.a.email_templates') }}</span>
                </i-button>
            </template>
        </a-result>
    </i-box>
</template>

<script setup>
import { defineComponent } from 'vue'
import { rule } from '@/mixins'

defineComponent({
    name: 'TranslateEmail',
})
</script>
