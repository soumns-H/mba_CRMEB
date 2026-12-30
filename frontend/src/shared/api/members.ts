import { authorized } from './authorizedClient'

export interface MemberFields {
  nickname: string
  mobile: string
  openid: string
  status: 0 | 1
  remark: string
}

export interface Member extends MemberFields {
  id: string
  avatar: string
  points: number
  levelCode?: string
  levelName?: string
  totalEarned?: number
  created_at: string
  updated_at: string
}

// 列表只下发脱敏标识，编辑时必须重新读取详情。
export type MemberRow = Omit<Member, 'remark' | 'updated_at'>
interface Query {
  keyword?: string
  status: '' | 0 | 1
  page: number
  page_size: number
}

export interface MemberTier {
  id: number
  code: string
  name: string
  upgradeThreshold: number
  multiplierHundredths: number
  discountPercent: number
  benefits: string[]
}

export interface LevelSettings {
  revision: number
  dailyBase: number
  tiers: MemberTier[]
}

const path = '/system/members'
export const membersApi = {
  levels(signal: AbortSignal) {
    return authorized.get<LevelSettings>('/system/member-levels', { signal })
  },
  saveLevels(body: Pick<LevelSettings, 'revision' | 'tiers'>) {
    return authorized.put<LevelSettings>('/system/member-levels', { body })
  },
  list(query: Query, signal: AbortSignal) {
    return authorized.get<{ list: MemberRow[]; total: number; page: number; page_size: number }>(
      path, { query: { ...query }, signal },
    )
  },
  get(id: string, signal: AbortSignal) {
    return authorized.get<Member>(path + '/' + id, { signal })
  },
  create(body: MemberFields) {
    return authorized.post<Member>(path, { body })
  },
  update(id: string, body: Partial<MemberFields>) {
    return authorized.put<Member>(path + '/' + id, { body })
  },
  remove(id: string) {
    return authorized.del<null>(path + '/' + id)
  },
}
