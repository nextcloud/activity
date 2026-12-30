/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { IRawActivity } from '../models/types.ts'

import { describe, expect, it } from 'vitest'
import wsData from '../__mocks__/@nextcloud/activity_ws.json'
import ActivityModel from '../models/ActivityModel.js'

describe('messageRichObjects', () => {
	it('returns the rich objects of the message', () => {
		const alice = { type: 'user', id: 'alice', name: 'Alice' }
		const activity = new ActivityModel({
			...wsData.ocs.data[1],
			message_rich: ['Hello {mention-user1}', { 'mention-user1': alice }],
		} as unknown as IRawActivity)

		expect(activity.messageRichObjects).toEqual({ 'mention-user1': alice })
	})

	it('returns an empty object when the message has no rich objects', () => {
		const activity = new ActivityModel({
			...wsData.ocs.data[1],
			message_rich: ['Hello', []],
		} as unknown as IRawActivity)

		expect(activity.messageRichObjects).toEqual({})
	})
})
