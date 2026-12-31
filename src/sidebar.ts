/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import LightningBolt from '@mdi/svg/svg/lightning-bolt.svg?raw'
import { registerSidebarTab } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'

const sidebarTabTag = 'activity-files-sidebar-tab'

if (window.customElements.get(sidebarTabTag) === undefined) {

	registerSidebarTab({
		id: 'activity',
		order: 50,
		displayName: t('activity', 'Activity'),
		iconSvgInline: LightningBolt,
		tagName: sidebarTabTag,
		async onInit() {
			const { default: ActivityTabElement } = await import('./sidebarElement.ts')
			if (!window.customElements.get(sidebarTabTag)) {
				window.customElements.define(sidebarTabTag, ActivityTabElement)
			}
		},
		enabled() {
			return true
		},
	})
}
