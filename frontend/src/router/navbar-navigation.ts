import type { User } from '@/types/auth'

export interface NavbarLink { label: string; to: string; icon: string }
export interface NavbarSection { label: string; items: NavbarLink[] }

export const ownerMain: NavbarLink[] = [
  { label: 'Tổng quan', to: '/owner', icon: 'overview' },
  { label: 'Công việc', to: '/owner/work', icon: 'tasks' },
  { label: 'Phòng', to: '/owner/rooms', icon: 'room' },
  { label: 'Tài chính', to: '/owner/finance', icon: 'wallet' },
]

export const ownerDirectory: NavbarSection[] = [
  { label: 'Điều hành', items: ownerMain.slice(0, 2) },
  { label: 'Quản lý thuê', items: [
    ownerMain[2]!,
    { label: 'Người thuê', to: '/owner/tenants', icon: 'person' },
    { label: 'Nhóm thuê', to: '/owner/groups', icon: 'people' },
    { label: 'Quá trình thuê', to: '/owner/stays', icon: 'calendar' },
  ] },
  { label: 'Tài chính', items: [
    { label: 'Tổng quan tài chính', to: '/owner/finance', icon: 'wallet' },
    { label: 'Hóa đơn', to: '/owner/invoices', icon: 'invoice' },
    { label: 'Biên nhận thu tiền', to: '/owner/payments', icon: 'receipt' },
    { label: 'Công nợ', to: '/owner/receivables', icon: 'wallet' },
    { label: 'Thu chi', to: '/owner/cash', icon: 'wallet' },
  ] },
  { label: 'Vận hành', items: [
    { label: 'Điện nước', to: '/owner/meters', icon: 'meter' },
    { label: 'Dịch vụ', to: '/owner/services', icon: 'settings' },
    { label: 'Báo hỏng', to: '/owner/maintenance', icon: 'repair' },
    { label: 'Thông báo chung', to: '/owner/announcements', icon: 'bell' },
    { label: 'Thông tin nhà trọ', to: '/owner/property', icon: 'home' },
    { label: 'Chờ xóa', to: '/owner/pending-deletions', icon: 'trash' },
  ] },
]

export const listingDirectory: NavbarSection = { label: 'Tiếp nhận', items: [
  { label: 'Thành viên khu trọ', to: '/owner/members', icon: 'people' },
  { label: 'Tin phòng cho thuê', to: '/owner/marketplace/listings', icon: 'room' },
  { label: 'Lịch xem và yêu cầu thuê', to: '/owner/marketplace/requests', icon: 'calendar' },
] }

export const tenantMain: NavbarLink[] = [
  { label: 'Phòng', to: '/tenant', icon: 'room' },
  { label: 'Hóa đơn', to: '/tenant/invoices', icon: 'invoice' },
  { label: 'Báo hỏng', to: '/tenant/maintenance', icon: 'repair' },
]

export const myStays: NavbarLink = { label: 'Lịch sử cư trú', to: '/tenant/stays', icon: 'calendar' }
const tenantRoom: NavbarLink = { ...tenantMain[0]!, label: 'Phòng của tôi' }

export const tenantDirectory: NavbarSection = { label: 'Nơi ở', items: [
  ...tenantMain.map(link => link.to === tenantRoom.to ? tenantRoom : link),
  myStays,
  { label: 'Thông tin cá nhân', to: '/tenant/profile', icon: 'person' },
] }

export const findRooms: NavbarLink = { label: 'Tìm phòng trọ', to: '/find-rooms', icon: 'search' }
export const myRequests: NavbarLink = { label: 'Yêu cầu của tôi', to: '/my-room-requests', icon: 'tasks' }
export const chooseProperty: NavbarLink = { label: 'Chọn khu trọ', to: '/properties', icon: 'home' }
export const myProperty: NavbarLink = { label: 'Khu trọ của tôi', to: '/tenant/workspace', icon: 'home' }
export const account: NavbarLink = { label: 'Tài khoản', to: '/account', icon: 'person' }

export function getWorkspaceLink(user: User | null | undefined): NavbarLink {
  if (!user) return findRooms
  if (user.needs_property) return chooseProperty
  if (user.role === 'owner') return ownerMain[0]!
  return user.properties ? myProperty : tenantRoom
}
