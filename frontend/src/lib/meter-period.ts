import type { MeterReading } from '@/types/billing'
import type { Occupancy, ServicePeriod } from '@/types/owner'
import { inputTime } from './billing'

export function suggestMeterPeriod(
  month: string,
  now: string,
  occupancy: Pick<Occupancy, 'started_at' | 'ended_at'>,
  service: Pick<ServicePeriod, 'id' | 'effective_from' | 'effective_until'>,
  latest?: Pick<MeterReading, 'occupancy_service_id' | 'period_end' | 'current_reading'>,
) {
  const serviceStart = inputTime(service.effective_from)
  const previousEnd = inputTime(latest?.period_end ?? '')
  const continuous = latest && (latest.occupancy_service_id === service.id || previousEnd === serviceStart)
  const monthStart = month ? `${month}-01T00:00:00` : ''
  const period_start = continuous ? previousEnd
    : [monthStart, inputTime(occupancy.started_at), serviceStart, previousEnd].sort().at(-1)!
  const previous_reading = period_start === previousEnd ? latest?.current_reading ?? '' : ''
  const startMonth = period_start.slice(0, 7)
  if (month && startMonth !== month) {
    return { period_start, period_end: '', previous_reading,
      hint: period_start < monthStart
        ? `Còn kỳ chưa ghi hết trong tháng ${startMonth}. Hãy chọn tháng đó để ghi tiếp.`
        : 'Dịch vụ này không còn khoảng chỉ số để ghi trong tháng đã chọn. Hãy kiểm tra tháng hoặc lịch sử chỉ số.' }
  }

  const [year, monthNumber] = startMonth.split('-').map(Number)
  const nextMonth = new Date(Date.UTC(year!, monthNumber!, 1)).toISOString().slice(0, 19)
  const limits = [nextMonth, now, occupancy.ended_at, service.effective_until]
  const cutoff = limits.filter((value): value is string => Boolean(value)).map(inputTime).sort()[0]!
  return cutoff > period_start
    ? { period_start, period_end: cutoff, previous_reading, hint: '' }
    : { period_start, period_end: '', previous_reading, hint: 'Chưa có khoảng thời gian mới để ghi. Hãy kiểm tra tháng và dịch vụ đã chọn.' }
}
