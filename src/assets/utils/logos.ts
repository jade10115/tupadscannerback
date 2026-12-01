const logoFiles = import.meta.glob('../assets/logo/*', {
  eager: true,
  import: 'default',
}) as Record<string, string>

const findLogo = (keyword: string): string => {
  const entry = Object.entries(logoFiles).find(([path]) =>
    path.toLowerCase().includes(keyword.toLowerCase())
  )
  return entry ? entry[1] : ''
}

export const doleLogo = findLogo('dolelogo')
export const tupadLogo = findLogo('tupadlogo')