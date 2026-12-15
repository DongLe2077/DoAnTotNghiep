// Vietnamese display uses dot for thousands and comma for the decimal part.
// Store/send a decimal string (never a floating-point rounded amount).
export function parseCurrencyInput(input: string, precision = 2): string | null {
  const text = input.trim().replace(/[\u00a0\u202f]/g, ' ').replace(/\s*(?:₫|đ|vnd)$/i, '').trim()
  if (!text) return ''
  const negative = text.startsWith('-')
  const unsigned = negative ? text.slice(1) : text
  let whole = '', fraction = ''
  if (unsigned.includes(',')) {
    const parts = unsigned.split(',')
    if (parts.length !== 2 || !parts[1]?.length) return null
    whole = parts[0] ?? ''; fraction = parts[1] ?? ''
    if (/^\d{1,3}(?:\.\d{3})+$/.test(whole)) whole = whole.replaceAll('.', '')
    else if (/^\d{1,3}(?: \d{3})+$/.test(whole)) whole = whole.replaceAll(' ', '')
  } else if (/^\d{1,3}(?:\.\d{3})+$/.test(unsigned)) {
    // In Vietnamese 2.500 means two thousand five hundred, not two and a half.
    whole = unsigned.replaceAll('.', '')
  } else if (/^\d{1,3}(?: \d{3})+$/.test(unsigned)) {
    whole = unsigned.replaceAll(' ', '')
  } else {
    const parts = unsigned.split('.')
    if (parts.length > 2 || (parts.length === 2 && !parts[1]?.length)) return null
    whole = parts[0] ?? ''; fraction = parts[1] ?? ''
  }
  const maxWhole = precision > 2 ? 14 : 16
  if (!/^\d+$/.test(whole) || whole.length > maxWhole || !/^\d*$/.test(fraction) || fraction.length > precision) return null
  const digits = whole.replace(/^0+(?=\d)/, '')
  return (negative ? '-' : '') + digits + (fraction ? '.' + fraction : '')
}
export function formatCurrencyInput(value: string, precision = 2): string {
  const maxWhole = precision > 2 ? 14 : 16
  if (!new RegExp('^-?\\d{1,' + maxWhole + '}(?:\\.\\d{1,' + precision + '})?$').test(value)) return value
  const [whole, fraction] = value.split('.')
  const negative = whole!.startsWith('-')
  const digits = negative ? whole!.slice(1) : whole!
  return (negative ? '-' : '') + digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.') + (fraction ? ',' + fraction : '')
}
function scaled(value: string, precision: number): bigint {
  const negative = value.startsWith('-')
  const [whole, fraction = ''] = (negative ? value.slice(1) : value).split('.')
  return (negative ? -1n : 1n) * BigInt(whole + fraction.padEnd(precision, '0'))
}
export function currencyValidity(value: string | null, precision: number, min?: string, max?: string): string {
  if (value === null) return 'Nhập số tiền hợp lệ, tối đa ' + precision + ' chữ số thập phân. Dùng dấu phẩy cho phần lẻ.'
  if (!value) return ''
  const current = scaled(value, precision)
  if (min !== undefined && current < scaled(min, precision)) return 'Số tiền tối thiểu là ' + formatCurrencyInput(min, precision) + ' đ.'
  if (max !== undefined && current > scaled(max, precision)) return 'Số tiền tối đa là ' + formatCurrencyInput(max, precision) + ' đ.'
  return ''
}
