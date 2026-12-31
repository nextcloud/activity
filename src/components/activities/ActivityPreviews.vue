<!--
  - SPDX-FileCopyrightText: 2021-2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<ul class="activity-entry__preview-wrapper">
		<li
			v-for="(preview, index) in previews"
			:key="preview.fileId ?? `preview-${index}`">
			<component
				:is="preview.link ? 'a' : 'span'"
				class="activity-entry__preview"
				:href="preview.link"
				@click="handlePreviewClick($event, preview)">
				<img
					class="activity-entry__preview-image"
					:class="{ 'activity-entry__preview-mimetype': preview.isMimeTypeIcon }"
					:src="preview.source"
					:alt="preview.link ? t('activity', 'Open {filename}', { filename: preview.filename }) : ''">
			</component>
		</li>
	</ul>
</template>

<script setup lang="ts">
import type { IPreview } from '../../models/types.ts'

import { File, Permission } from '@nextcloud/files'
import { getRemoteURL, getRootPath } from '@nextcloud/files/dav'
import { translate as t } from '@nextcloud/l10n'
import { canView, getViewer } from '@nextcloud/viewer'
import logger from '../../utils/logger.ts'

defineProps<{ previews: IPreview[] }>()

/**
 * Open supported files in the viewer, otherwise follow the preview link.
 *
 * @param event The click event
 * @param preview The preview to open
 */
function handlePreviewClick(event: MouseEvent, preview: IPreview) {
	if (!preview.filePath) {
		return
	}
	// The activity says nothing of the permissions, so read only: the
	// viewer then offers no edit it cannot save
	const file = new File({
		id: preview.fileId,
		source: getRemoteURL() + getRootPath() + preview.filePath.replace(/^\/[^/]+\/files/, ''),
		root: getRootPath(),
		mime: preview.mimeType,
		owner: null,
		permissions: Permission.READ,
		attributes: { hasPreview: !preview.isMimeTypeIcon },
	})
	if (!canView(file)) {
		return
	}
	event.preventDefault()
	event.stopPropagation()
	getViewer().open([file], file).catch((error) => {
		logger.error('Could not open the file in the viewer', { error })
	})
}
</script>

<style lang="scss" scoped>
.activity-entry {
	&__preview-wrapper {
		flex: 0 0 100%;
		gap: 12px;
		padding-inline-start: 24px;
		display: flex;
		flex-wrap: wrap;
	}

	&__preview:hover {
		opacity: .75;
	}

	&__preview-image {
		height: 50px;
		width: 50px;

		&:not(.activity-entry__preview-mimetype) {
			border: 2px solid var(--color-border);
			border-radius: var(--border-radius-large);

			&:hover {
				border-color: var(--color-main-text);
				outline: 2px solid var(--color-main-background);
			}
		}
	}
}
</style>
