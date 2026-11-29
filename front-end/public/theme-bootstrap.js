(() => {
  let mode = 'system'
  try { mode = localStorage.getItem('kspicy-theme') || 'system' } catch { /* private browsing */ }
  const staffRoute = location.pathname.startsWith('/staff')
  const dark = !staffRoute && (mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches))
  document.documentElement.dataset.theme = dark ? 'dark' : 'light'
  document.documentElement.style.colorScheme = dark ? 'dark' : 'light'
})()
