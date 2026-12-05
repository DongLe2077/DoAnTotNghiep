import { describe, expect, it } from 'vitest'
import { suggestMeterPeriod } from './meter-period'

const stay = { started_at: '2026-08-01 00:00:00', ended_at: null }
const service = { id: 28, effective_from: '2026-08-01 00:00:00', effective_until: null }
const december = '2026-12-02T09:00:00'
const latest = { occupancy_service_id: 28, period_end: '2026-11-30 00:59:00', current_reading: '155.000' }

describe('meter reading period suggestions', () => {
  it('continues the last reading and suggests the exact month cutoff', () => {
    expect(suggestMeterPeriod('2026-11', december, stay, service, latest)).toEqual({
      period_start: '2026-11-30T00:59:00', period_end: '2026-12-01T00:00:00',
      previous_reading: '155.000', hint: '',
    })
  })

  it('starts at the chosen month when there is no reading and caps the ongoing month at now', () => {
    expect(suggestMeterPeriod('2026-12', december, stay, service)).toMatchObject({
      period_start: '2026-12-01T00:00:00', period_end: december, previous_reading: '',
    })
  })

  it('uses the earliest service or stay cutoff', () => {
    expect(suggestMeterPeriod('2026-11', december, { ...stay, ended_at: '2026-11-25 15:00:00' },
      { ...service, effective_from: '2026-11-04 00:00:00', effective_until: '2026-11-23 08:00:00' })).toMatchObject({
      period_start: '2026-11-04T00:00:00', period_end: '2026-11-23T08:00:00',
    })
  })

  it('keeps adjacent price periods on the same meter reading', () => {
    expect(suggestMeterPeriod('2026-11', december, stay, { ...service, id: 31, effective_from: latest.period_end }, latest))
      .toMatchObject({ period_start: '2026-11-30T00:59:00', previous_reading: '155.000' })
  })

  it('explains why a missing earlier period cannot be skipped', () => {
    expect(suggestMeterPeriod('2026-12', december, stay, service, latest)).toMatchObject({
      period_end: '', hint: expect.stringContaining('2026-11'),
    })
  })

  it('uses the month of the next available reading in the all-months view', () => {
    expect(suggestMeterPeriod('', '2027-01-03T09:00:00', stay, service, { ...latest, period_end: '2026-12-18 11:00:00' }))
      .toMatchObject({ period_start: '2026-12-18T11:00:00', period_end: '2027-01-01T00:00:00' })
  })
})
