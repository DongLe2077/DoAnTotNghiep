import { describe, expect, it } from 'vitest'
import { interpolateMetric } from './data-motion'

describe('display-only KPI interpolation', () => {
  it('interpolates Vietnamese amounts and preserves exact final decimals', () => {
    expect(interpolateMetric('0', '1.234.567,25 ₫', .5)).toBe('617.283,62 ₫')
    expect(interpolateMetric('0', '1.234.567,25 ₫', 1)).toBe('1.234.567,25 ₫')
  })
  it('handles decreasing and negative values', () => {
    expect(interpolateMetric('2.000 ₫', '-1.000 ₫', .5)).toBe('500 ₫')
    expect(interpolateMetric('2.000 ₫', '-1.000 ₫', 1)).toBe('-1.000 ₫')
  })
  it('never rounds large amounts through a JavaScript number', () => {
    expect(interpolateMetric('0', '9.999.999.999.999.999,99 ₫', .5)).toBe('4.999.999.999.999.999,99 ₫')
  })
  it('keeps labels, empty values, percentages and separate numerator/denominator', () => {
    expect(interpolateMetric('2 / 8', '6 / 12', .5)).toBe('4 / 10')
    expect(interpolateMetric('0', '+12,5%', .5)).toBe('+6,2%')
    expect(interpolateMetric('0', '17 yêu cầu', 1)).toBe('17 yêu cầu')
    expect(interpolateMetric('0', 'Chưa có lịch sử', .5)).toBe('Chưa có lịch sử')
    expect(interpolateMetric('0', '—', .5)).toBe('—')
  })
})
