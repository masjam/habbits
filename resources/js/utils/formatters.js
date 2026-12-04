const numberFmt = new Intl.NumberFormat('id-ID')
const currencyFmt = new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
})

export function formatNumber(val) {
    return numberFmt.format(Number(val) || 0)
}

export function formatRupiah(val) {
    return currencyFmt.format(Number(val) || 0)
}

export function formatPercent(val, decimals = 0) {
    const num = Number(val) || 0
    return `${num.toFixed(decimals)}%`
}

export function formatShortDate(dateStr) {
    if (!dateStr) return '-'
    const d = new Date(dateStr)
    if (Number.isNaN(d.getTime())) return String(dateStr)
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })
}

export function formatTime(timeStr) {
    if (!timeStr) return '--:--'
    return String(timeStr).slice(0, 5)
}

const ID_MONTHS = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
]

export function formatIsoDateId(dateStr) {
    if (!dateStr) return '-'
    const str = String(dateStr)
    const match = str.match(/^(\d{4})-(\d{2})-(\d{2})/)
    if (!match) return str
    const [, year, month, day] = match
    const monthIdx = Number(month) - 1
    const dayNum = Number(day)
    if (monthIdx < 0 || monthIdx >= 12 || dayNum < 1 || dayNum > 31) return str
    return `${dayNum} ${ID_MONTHS[monthIdx]} ${year}`
}

export function getVoucherStatusBadge(voucher) {
    if (voucher?.is_redeemed) {
        const isRfid = Boolean(voucher.is_rfid_converted) || String(voucher.transaction_code || '').startsWith('TOPUP-VCR-')
        return isRfid
            ? {
                key: 'rfid',
                label: 'Masuk Saldo RFID',
                cls: 'bg-sky-50 text-sky-700 border-sky-200 dark:bg-sky-950/60 dark:text-sky-300 dark:border-sky-800/60',
            }
            : {
                key: 'koperasi',
                label: 'Ditukarkan di Koperasi',
                cls: 'bg-slate-100 text-slate-700 border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700',
            }
    }
    if (voucher?.is_expired) {
        return {
            key: 'expired',
            label: 'Kedaluwarsa',
            cls: 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/60 dark:text-rose-300 dark:border-rose-800/60',
        }
    }
    return {
        key: 'available',
        label: 'Tersedia / Belum Ditukarkan',
        cls: 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800/60',
    }
}
