// Free Philippine Standard Geographic Code (PSGC) API. No key needed.
// Lists are cached in memory and in localStorage so each list is fetched once.
const BASE = 'https://psgc.gitlab.io/api'
export const REGION_VIII = '080000000'

export interface PsgcItem {
  code: string
  name: string // already cleaned + UPPERCASE, e.g. "SAMAR", "BASEY"
}

// "Samar (Western Samar)" -> "SAMAR", "City of Tacloban (Capital)" -> "CITY OF TACLOBAN"
const clean = (n: string): string =>
  n.replace(/\s*\(.*?\)\s*/g, ' ').replace(/\s+/g, ' ').trim().toUpperCase()

const pending = new Map<string, Promise<PsgcItem[]>>()

async function load(path: string): Promise<PsgcItem[]> {
  const hit = pending.get(path)
  if (hit) return hit

  const p = (async (): Promise<PsgcItem[]> => {
    const key = 'psgc:v1:' + path
    try {
      const cached = localStorage.getItem(key)
      if (cached) {
        const parsed = JSON.parse(cached) as PsgcItem[]
        if (Array.isArray(parsed) && parsed.length) return parsed
      }
    } catch {
      /* storage blocked: ignore */
    }

    const ctrl = new AbortController()
    const timer = setTimeout(() => ctrl.abort(), 15000)
    try {
      const res = await fetch(BASE + path, { signal: ctrl.signal })
      if (!res.ok) throw new Error(`PSGC ${res.status}`)
      const raw = (await res.json()) as Array<{ code: string; name: string }>
      const items = raw
        .map((r) => ({ code: String(r.code), name: clean(String(r.name)) }))
        .sort((a, b) => a.name.localeCompare(b.name))
      try {
        localStorage.setItem(key, JSON.stringify(items))
      } catch {
        /* ignore */
      }
      return items
    } finally {
      clearTimeout(timer)
    }
  })()

  pending.set(path, p)
  p.catch(() => pending.delete(path)) // allow retry after a failure
  return p
}

export const getProvinces = () => load(`/regions/${REGION_VIII}/provinces/`)
export const getLgus = (provinceCode: string) => load(`/provinces/${provinceCode}/cities-municipalities/`)
export const getBarangays = (lguCode: string) => load(`/cities-municipalities/${lguCode}/barangays/`)

// "CITY OF TACLOBAN" / "TACLOBAN CITY" / "TACLOBAN" all compare equal
export const lguKey = (v: string): string =>
  v
    .toLowerCase()
    .replace(/\b(city of|municipality of|city|municipality)\b/g, '')
    .replace(/[^a-z0-9]/g, '')

// Congressional districts are not part of PSGC, so they are fixed lists.
// Values match the existing LOB convention (1ST, 2ND ...). Please verify.
export const DISTRICTS: Record<string, string[]> = {
  'LEYTE': ['1ST', '2ND', '3RD', '4TH', '5TH'],
  'SOUTHERN LEYTE': ['1ST', '2ND'],
  'SAMAR': ['1ST', '2ND'],
  'NORTHERN SAMAR': ['1ST', '2ND'],
  'EASTERN SAMAR': ['LONE'],
  'BILIRAN': ['LONE'],
}
export const districtsFor = (province: string): string[] => DISTRICTS[province.trim().toUpperCase()] ?? []
