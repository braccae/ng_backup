<!--
  - SPDX-FileCopyrightText: 2026 Dillard Blom
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('ng_backup', 'Restore')"
		:description="t('ng_backup', 'Pick a restore point and tick files and folders in one folder, or select the folder itself: a user\'s files, deleted files (files_trashbin) or older versions (files_versions), or a Team folder (__groupfolders). Restores run in the background and go through Nextcloud, so overwritten files keep their old content as a version and removed files go to the trash.')">
		<div class="ngb-row">
			<NcSelect v-model="target" :options="status.targets" label="name" :input-label="t('ng_backup', 'Location')" :clearable="false" />
			<NcSelect v-if="target" v-model="snapshot" :options="snapshots" label="displayLabel" class="ngb-snapshot" :input-label="t('ng_backup', 'Restore point')" :clearable="false" />
		</div>

		<template v-if="snapshot">
			<div class="ngb-row ngb-marks">
				<NcTextField v-model="note" class="ngb-note" :maxlength="500" :label="t('ng_backup', 'Note (can be changed later)')" />
				<NcButton :disabled="marking || note.trim() === (snapshot.note ?? '')" @click="saveNote">{{ t('ng_backup', 'Save note') }}</NcButton>
				<NcCheckboxRadioSwitch :model-value="snapshot.pinned" :disabled="marking" @update:model-value="savePinned">
					{{ t('ng_backup', 'Pin: the retention policy does not remove this restore point') }}
				</NcCheckboxRadioSwitch>
			</div>
			<div class="ngb-crumbs">
				<NcButton variant="tertiary" @click="open('data')">data</NcButton>
				<template v-for="(crumb, i) in crumbs" :key="crumb.path">
					<span>/</span>
					<NcButton variant="tertiary" :disabled="i === crumbs.length - 1" @click="open(crumb.path)">{{ crumb.name }}</NcButton>
				</template>
			</div>
			<p v-if="namesError" class="ngb-muted">
				{{ t('ng_backup', 'The names of the files could not be read from the database in this restore point, so their numbers are shown: {error}', { error: namesError }) }}
			</p>
			<NcLoadingIcon v-if="loading" />
			<div v-else-if="items.length" class="ngb-table-wrap">
				<table class="ngb-entries">
					<thead>
						<tr>
							<th class="ngb-tick">
								<NcCheckboxRadioSwitch v-if="here && restorable.length > 1" :model-value="checked.length === restorable.length"
									:indeterminate="checked.length > 0 && checked.length < restorable.length" :aria-label="t('ng_backup', 'Select all')"
									@update:model-value="selectAll" />
							</th>
							<th>{{ t('ng_backup', 'Name') }}</th>
							<th class="ngb-num">{{ t('ng_backup', 'Size') }}</th>
							<th class="ngb-num">{{ t('ng_backup', 'Files') }}</th>
							<th>{{ t('ng_backup', 'Modified') }}</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="item in items" :key="item.name" :class="{ selected: checked.includes(join(item.name)) }">
							<td class="ngb-tick">
								<NcCheckboxRadioSwitch v-if="item.restore" :model-value="checked.includes(join(item.name))"
									:aria-label="t('ng_backup', 'Select {name}', { name: shown(item) })" @update:model-value="tick(item, $event)" />
							</td>
							<td>
								<NcButton v-if="item.type === 'dir'" variant="tertiary" @click="open(join(item.name))">
									📁 {{ shown(item) }}<span v-if="item.label" class="ngb-muted"> ({{ t('ng_backup', 'number {id}', { id: item.name }) }})</span>
								</NcButton>
								<span v-else class="ngb-file">📄 {{ shown(item) }}</span>
							</td>
							<td class="ngb-num ngb-muted">{{ formatSize(item.size) }}</td>
							<td class="ngb-num ngb-muted">{{ item.type === 'dir' ? item.files : '' }}</td>
							<td class="ngb-muted">{{ item.mtime ? formatDateTime(item.mtime) : '' }}</td>
						</tr>
					</tbody>
				</table>
			</div>
			<p v-else-if="!error" class="ngb-muted">{{ t('ng_backup', 'This folder is empty.') }}</p>
			<NcButton v-if="here && !wholeFolder" variant="tertiary" @click="selectFolder">{{ t('ng_backup', 'Select this folder') }}</NcButton>

			<div v-if="selection.length" class="ngb-restore">
				<p v-if="selection.length === 1">{{ t('ng_backup', 'Selected: {path}, from the restore point of {date}', { path: selection[0], date: snapshotLabel(snapshot) }) }}</p>
				<p v-else>{{ n('ng_backup', 'Selected: {count} item in {path}, from the restore point of {date}', 'Selected: {count} items in {path}, from the restore point of {date}', selection.length, { count: selection.length, path, date: snapshotLabel(snapshot) }) }}</p>
				<p v-if="selection.length > 1 && mode === 'new-folder'" class="ngb-muted">{{ t('ng_backup', 'They all go into the same new folder.') }}</p>
				<p v-if="selection.length > 1 && mode === 'replace'" class="ngb-muted">{{ t('ng_backup', 'Only the content of the selected folders is replaced; what else is in this folder stays as it is. To replace the whole folder, use Select this folder.') }}</p>
				<p v-if="selection.length > maxItems" class="ngb-err">{{ t('ng_backup', 'At most {max} items at once: select fewer, or select the folder itself.', { max: maxItems }) }}</p>
				<p v-if="kindNote" class="ngb-muted">{{ kindNote }}</p>
				<NcCheckboxRadioSwitch v-for="m in availableModes" :key="m.id" v-model="mode" :value="m.id" type="radio" name="ngb-mode">{{ m.label }}</NcCheckboxRadioSwitch>
				<NcButton variant="primary" :disabled="busy || selection.length > maxItems" @click="restore">{{ t('ng_backup', 'Restore') }}</NcButton>
			</div>
			<details class="ngb-whole">
				<summary>{{ t('ng_backup', 'The whole server back to this restore point') }}</summary>
				<p>{{ t('ng_backup', 'After a failed upgrade, ransomware or a large mistake, the whole installation can go back to this restore point: database, files of all users and config.php. That runs with occ on the server, in maintenance mode. First a backup of the installation as it is now is made and pinned, so the restore can be undone. Files made since are moved aside, not deleted.') }}</p>
				<pre class="ngb-command">{{ wholeCommand }}</pre>
				<p class="ngb-muted">{{ t('ng_backup', 'After ransomware, add --compare-content. See the Docs tab, section 9.') }}</p>
			</details>
		</template>
		<NcNoteCard v-if="message" type="success">{{ message }}</NcNoteCard>
		<NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
	</NcSettingsSection>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import api from '../api.js'
import { formatDateTime, formatSize } from '../format.js'

const props = defineProps({ status: { type: Object, required: true } })
const emit = defineEmits(['changed'])

const target = ref(props.status.targets[0] ?? null)
const snapshots = ref([])
const snapshot = ref(null)
const path = ref('data')
const items = ref([])
const loading = ref(false)
// Ticked rows of the open folder (their paths), or the open folder itself; neither survives opening another folder.
const checked = ref([])
const wholeFolder = ref(false)
const maxItems = 1000 // AdminApiController::RESTORE_MAX_PATHS
const mode = ref('new-folder')
const busy = ref(false)
const error = ref('')
const message = ref('')
const modes = [
	{ id: 'new-folder', label: t('ng_backup', 'New folder: into "Restored {date}" (nothing existing is changed)', { date: 'YYYY-MM-DD HH.MM' }) },
	{ id: 'merge', label: t('ng_backup', 'Merge: into the original place; files from the backup overwrite the ones there (old content kept as a version), other files stay') },
	{ id: 'replace', label: t('ng_backup', 'Replace: the original place becomes as in the backup; files that are not in the backup go to the trash') },
]

const note = ref('')
const marking = ref(false)

const snapshotLabel = (s) => (s.pinned ? '📌 ' : '') + formatDateTime(s.createdAt) + (s.label ? ' – ' + s.label : '') + (s.note ? ' – ' + s.note : '')
const join = (name) => path.value + '/' + name
// The older versions of a Team folder are kept per file number, each version under its time: the
// path of the file from the server (RestoreService::versionLabels()), the time as a date.
const labels = ref({})
const namesError = ref('')
const shown = (item) => item.label
	?? (here.value === 'team-versions' && item.type === 'file' && /^\d{9,11}$/.test(item.name)
		? t('ng_backup', 'Version of {date}', { date: formatDateTime(Number(item.name)) })
		: item.name)
// What the open folder and the selection restore to (files, trash, versions, team), from the server
const here = ref(null)
// Deleted files and older versions: into a new folder only (RestoreService::isHistory())
const isHistory = (kind) => ['trash', 'versions', 'team-trash', 'team-versions'].includes(kind)
const restorable = computed(() => items.value.filter((item) => item.restore))
const selection = computed(() => wholeFolder.value ? [path.value] : checked.value)
const selectedKind = computed(() => wholeFolder.value ? here.value : (restorable.value.find((item) => join(item.name) === checked.value[0])?.restore ?? null))
watch(selectedKind, (kind) => {
	if (isHistory(kind)) {
		mode.value = 'new-folder'
	}
})
// Several only where the open folder can be restored itself: they then restore in one go (RestoreService::selectionKind()).
function tick(item, on) {
	const p = join(item.name)
	wholeFolder.value = false
	checked.value = on ? (here.value ? [...checked.value.filter((c) => c !== p), p] : [p]) : checked.value.filter((c) => c !== p)
}
function selectAll(on) {
	wholeFolder.value = false
	checked.value = on ? restorable.value.map((item) => join(item.name)) : []
}
function selectFolder() {
	checked.value = []
	wholeFolder.value = true
}
const availableModes = computed(() => isHistory(selectedKind.value) ? modes.slice(0, 1) : modes)
// occ for an in-place restore of the whole server to the chosen restore point
const wholeCommand = computed(() => {
	const name = target.value?.name ?? ''
	// occ reads a name of only digits as a location id: then the id itself
	const quoted = /^[0-9]+$/.test(name) ? String(target.value?.id ?? name)
		: /^[A-Za-z0-9._-]+$/.test(name) ? name : "'" + name.replace(/'/g, "'\\''") + "'"
	return 'occ backup:restore:full ' + quoted + ' ' + (snapshot.value?.id ?? '') + ' --in-place'
})

const kindNote = computed(() => ({
	trash: t('ng_backup', 'Deleted files: they go into a new folder "Restored {date} (deleted files)" in the user\'s files, with the time they were deleted in their names. The trash itself is not changed.', { date: 'YYYY-MM-DD HH.MM' }),
	versions: t('ng_backup', 'Older versions: they go into a new folder "Restored {date} (versions)" in the user\'s files, with the time of each version in its name. The version history itself is not changed.', { date: 'YYYY-MM-DD HH.MM' }),
	'team-trash': t('ng_backup', 'Deleted files of a Team folder: they go into a new folder "Restored {date} (deleted files)" in the Team folder, with the time they were deleted in their names. The trash itself is not changed.', { date: 'YYYY-MM-DD HH.MM' }),
	'team-versions': t('ng_backup', 'Older versions of a Team folder: they go into a new folder "Restored {date} (versions)" in the Team folder, under the path of their file (or "file <number>" for a file that was deleted before the backup) and with the time of each version in its name. The Team folder keeps them by a number per file; the list shows the path of the file next to it. The version history itself is not changed.', { date: 'YYYY-MM-DD HH.MM' }),
	team: t('ng_backup', 'Team folder: written through the files of a member who can change files in it (you, if you are one), so versions and the trash work as for user files.'),
})[selectedKind.value] ?? '')
const crumbs = computed(() => {
	const parts = path.value.split('/').slice(1)
	return parts.map((name, i) => {
		const p = ['data', ...parts.slice(0, i + 1)].join('/')
		return { name: labels.value[p] ?? name, path: p }
	})
})

watch(target, async (tg) => {
	snapshot.value = null
	const list = tg ? await api.snapshots(tg.id) : []
	snapshots.value = list.map(s => ({ ...s, displayLabel: snapshotLabel(s) }))
	snapshot.value = snapshots.value[0] ?? null
}, { immediate: true })
watch(snapshot, (s) => { note.value = s?.note ?? ''; labels.value = {}; open('data') })

// Changes the snapshot in place: choosing another one, which opens its folders again, is not needed
async function mark(call, change) {
	const s = snapshot.value
	marking.value = true
	error.value = message.value = ''
	try {
		await call(target.value.id, s.id)
		change(s)
		s.displayLabel = snapshotLabel(s)
		emit('changed')
	} catch (e) {
		error.value = e.message
	} finally {
		marking.value = false
	}
}
const saveNote = () => {
	const text = note.value.trim()
	return mark((targetId, id) => api.setSnapshotNote(targetId, id, text), (s) => { s.note = text })
}
const savePinned = (pinned) => mark((targetId, id) => api.setSnapshotPinned(targetId, id, pinned), (s) => { s.pinned = pinned })

// Only the answer to the last folder opened counts: an earlier one can arrive later.
let request = 0

async function open(p) {
	if (!snapshot.value) {
		return
	}
	const mine = ++request
	path.value = p
	checked.value = []
	wholeFolder.value = false
	items.value = [] // if this fails, the rows of the folder before must not be selectable under this path
	here.value = null
	namesError.value = ''
	loading.value = true
	error.value = ''
	try {
		const listing = await api.browse(target.value.id, snapshot.value.id, p)
		if (mine === request) {
			items.value = listing.items
			here.value = listing.restore
			namesError.value = listing.namesError ?? ''
			for (const item of listing.items) {
				if (item.label) {
					labels.value[join(item.name)] = item.label
				}
			}
		}
	} catch (e) {
		if (mine === request) {
			error.value = e.message
		}
	} finally {
		if (mine === request) {
			loading.value = false
		}
	}
}

async function restore() {
	busy.value = true
	error.value = message.value = ''
	try {
		await confirmPassword()
		await api.startRestore(target.value.id, snapshot.value.id, selection.value, mode.value)
		message.value = t('ng_backup', 'Restore queued. It runs with the next cron job; progress is shown under Backups.')
		emit('changed')
	} catch (e) {
		error.value = e.message
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.ngb-row { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.ngb-row :deep(.v-select.ngb-snapshot) { min-width: min(360px, 100%); }
.ngb-marks { align-items: flex-end; }
.ngb-note { max-width: 360px; }
.ngb-crumbs { display: flex; align-items: center; flex-wrap: wrap; }
.ngb-table-wrap { overflow-x: auto; }
.ngb-entries { border-collapse: collapse; width: 100%; max-width: 900px; }
.ngb-entries th { text-align: start; font-weight: normal; color: var(--color-text-maxcontrast); padding: 4px 8px; }
.ngb-entries td { padding: 0 8px; height: 40px; border: none; }
.ngb-entries .ngb-num { text-align: end; white-space: nowrap; }
.ngb-entries tbody tr:hover { background: var(--color-background-hover); }
.ngb-entries tr.selected { background: var(--color-primary-element-light); }
.ngb-entries .ngb-tick { width: 44px; padding: 0; }
.ngb-file { padding-inline-start: 12px; overflow-wrap: anywhere; }
.ngb-muted { color: var(--color-text-maxcontrast); }
.ngb-whole { margin-top: 1.5em; }
.ngb-whole summary { cursor: pointer; font-weight: bold; }
.ngb-command { white-space: pre-wrap; word-break: break-all; padding: 0.5em 0.75em; background: var(--color-background-dark); border-radius: var(--border-radius); }
.ngb-err { color: var(--color-error-text); }
.ngb-restore { display: flex; flex-direction: column; gap: 8px; margin-top: 12px; max-width: 700px; }
</style>
