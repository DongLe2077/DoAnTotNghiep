import { describe, expect, it } from 'vitest'
import { currencyValidity, formatCurrencyInput, parseCurrencyInput } from './currency-input'
describe('Vietnamese amounts', () => {
  it.each([
    ['150000','150000'], ['150.000','150000'], ['1.250.000,50','1250000.50'],
    ['2 500 000 đ','2500000'], ['-50.000','-50000'], ['150000.50','150000.50'], ['0,01','0.01'],
    ['',''], ['1e6',null], ['2.4.00',null], ['150,123',null], ['1,2,3',null],
    ['99.999.999.999.999.999',null],
  ])('parses %s as %s', (input, expected) => expect(parseCurrencyInput(input)).toBe(expected))
  it('retains four fractional digits for unit price, and treats dots as grouping', () => {
    expect(parseCurrencyInput('2.500,1254',4)).toBe('2500.1254')
    expect(parseCurrencyInput('2500.1254',4)).toBe('2500.1254')
    expect(parseCurrencyInput('2.500',4)).toBe('2500')
    expect(formatCurrencyInput('2500.1254',4)).toBe('2.500,1254')
  })
  it('formats without losing precision and checks ranges', () => {
    expect(formatCurrencyInput('1234567890123456.90')).toBe('1.234.567.890.123.456,90')
    expect(currencyValidity('0',2,'0.01')).not.toBe('')
    expect(currencyValidity('0.01',2,'0.01')).toBe('')
    expect(currencyValidity('-1000',2,'0')).not.toBe('')
    expect(currencyValidity('1001',2,'0','1000')).not.toBe('')
  })
})

