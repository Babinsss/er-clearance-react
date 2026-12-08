const MONTH_ABBR = [
    'Jan.',
    'Feb.',
    'Mar.',
    'Apr.',
    'May',
    'Jun.',
    'Jul.',
    'Aug.',
    'Sep.',
    'Oct.',
    'Nov.',
    'Dec.',
];

export function todayIso() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

export function nowTimeHm() {
    const d = new Date();
    return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

export function formatSlipDate(isoDate) {
    if (!isoDate) {
        return '';
    }
    const clean = String(isoDate).slice(0, 10);
    const parts = clean.split('-');
    if (parts.length !== 3) {
        return clean;
    }
    const year = Number(parts[0]);
    const monthIdx = Number(parts[1]) - 1;
    const day = Number(parts[2]);
    if (!year || monthIdx < 0 || monthIdx > 11 || !day) {
        return clean;
    }
    return `${MONTH_ABBR[monthIdx]} ${String(day).padStart(2, '0')}, ${year}`;
}

export function formatTime12Hour(timeStr) {
    if (!timeStr) {
        return '';
    }
    const clean = String(timeStr).trim();
    const match = clean.match(/^(\d{1,2}):(\d{2})/);
    if (!match) {
        return clean;
    }
    let hours = Number(match[1]);
    const mins = match[2];
    const ampm = hours >= 12 ? 'PM' : 'AM';
    hours = hours % 12 || 12;
    return `${String(hours).padStart(2, '0')}:${mins} ${ampm}`;
}

export function formatLogTimestamp(isoTimestamp) {
    if (!isoTimestamp) {
        return '';
    }
    const parsed = new Date(isoTimestamp);
    if (Number.isNaN(parsed.getTime())) {
        return String(isoTimestamp);
    }
    const abbr = MONTH_ABBR[parsed.getMonth()];
    const day = String(parsed.getDate()).padStart(2, '0');
    const year = parsed.getFullYear();
    const hm = `${String(parsed.getHours()).padStart(2, '0')}:${String(parsed.getMinutes()).padStart(2, '0')}`;
    return `${abbr} ${day}, ${year} · ${formatTime12Hour(hm)}`;
}

const DISPOSITION_MAP = {
    DISCH: 'IMPROVED',
    IMPR: 'IMPROVED',
    IMPROVED: 'IMPROVED',
    RECOV: 'IMPROVED',
    'DISCHARGED / IMPROVED': 'IMPROVED',
    DAMA: 'HAMA',
    HAMA: 'HAMA',
    'HAMA / DAMA': 'HAMA',
    TRANS: 'TRANSFERRED',
    TRANSFERRED: 'TRANSFERRED',
    DIEDD: 'DIED',
    EXPIR: 'DIED',
    XPIRE: 'DIED',
    DIED: 'DIED',
    EXPIRED: 'DIED',
    ABSC: 'ABSCONDED',
    ABSCONDED: 'ABSCONDED',
};

export function mapDispositionLabel(raw) {
    const key = String(raw || '').trim().toUpperCase();
    return DISPOSITION_MAP[key] || '';
}
