export function describeStbSyncWatchdog(watchdog = {}) {
  const status = String(watchdog?.status || '').toLowerCase()

  if (status === 'warning') {
    return {
      label: 'Terlambat',
      badgeClass: 'error',
      detail: watchdog.message || 'STB belum menyelesaikan order sync dalam batas waktu.',
      lastCompletedAt: watchdog.last_completed_at || null
    }
  }

  if (status === 'ok') {
    return {
      label: 'Normal',
      badgeClass: 'success',
      detail: watchdog.message || 'Order sync STB selesai dalam batas waktu.',
      lastCompletedAt: watchdog.last_completed_at || null
    }
  }

  return {
    label: 'Belum ada data',
    badgeClass: 'neutral',
    detail: watchdog.message || 'Riwayat penyelesaian order sync STB belum tersedia.',
    lastCompletedAt: watchdog.last_completed_at || null
  }
}
