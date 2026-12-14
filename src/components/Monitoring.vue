<!--
  - SPDX-FileCopyrightText: 2026 Dillard Blom
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('ng_backup', 'Monitoring')"
		:description="t('ng_backup', 'A read-only address where a monitoring tool sees whether the backups are in order: one overall status, and per location its name, the last successful backup, its size and whether the last backup succeeded. Off until you create a key.')">
		<p v-if="status.monitoring.enabled">
			{{ t('ng_backup', 'On. Address:') }} <code>{{ status.monitoring.url }}</code><br>
			{{ t('ng_backup', 'The key goes in the header {header}.', { header: status.monitoring.header }) }}
		</p>
		<NcNoteCard v-if="key" type="success">
			<p>{{ t('ng_backup', 'Copy the key now, it is not shown again:') }}</p>
			<code class="ngb-key">{{ key }}</code>
		</NcNoteCard>
		<div class="ngb-row">
			<NcButton :disabled="busy" @click="create">{{ status.monitoring.enabled ? t('ng_backup', 'Replace the key') : t('ng_backup', 'Create a key') }}</NcButton>
			<NcButton v-if="status.monitoring.enabled" :disabled="busy" @click="revoke">{{ t('ng_backup', 'Revoke the key') }}</NcButton>
		</div>
		<NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
	</NcSettingsSection>
</template>

<script setup>
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import api from '../api.js'

const props = defineProps({ status: { type: Object, required: true } })
const emit = defineEmits(['changed'])
const key = ref('')
const busy = ref(false)
const created = ref(false) // a key was created here; status may not show it yet
const error = ref('')

async function change(action) {
	busy.value = true
	error.value = ''
	try {
		await confirmPassword()
		key.value = (await action()).key ?? ''
		created.value = key.value !== ''
		emit('changed')
	} catch (e) {
		error.value = e?.message || ''
	} finally {
		busy.value = false
	}
}

function create() {
	// Also before the refreshed status arrives: a key was just created and copied
	if (!(props.status.monitoring.enabled || created.value) || window.confirm(t('ng_backup', 'Replace the key? Monitoring tools that use the current key stop working until they get the new one.'))) {
		change(api.createMonitoringKey)
	}
}

function revoke() {
	if (window.confirm(t('ng_backup', 'Revoke the key? This turns the address off.'))) {
		change(api.revokeMonitoringKey)
	}
}
</script>

<style scoped>
.ngb-row { display: flex; gap: 8px; margin-top: 12px; }
.ngb-key { overflow-wrap: anywhere; user-select: all; }
</style>
