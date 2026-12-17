/**
 * Shared ward-to-cost-center routing helpers for frontend views.
 */
export function isErWard(wardStr) {
    const ward = (wardStr || '').toLowerCase().trim();
    return ward === 'emergency room' || ward === 'er' || ward.includes('emergency');
}

export function isOutpatientWard(wardStr) {
    const ward = (wardStr || '').toLowerCase().trim();
    return (
        ward.includes('outpatient') ||
        ward.includes('opd') ||
        ward.includes('hemodialysis') ||
        ward.includes('dialysis') ||
        ward.includes('hdu')
    );
}

export function isAdmittedWard(wardStr) {
    return !isErWard(wardStr) && !isOutpatientWard(wardStr);
}

export function supportsAdditionalClearance(wardStr) {
    return isAdmittedWard(wardStr);
}

export function parseArrivalDate(value) {
    if (!value) return null;
    const raw = String(value).trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
        const [y, m, d] = raw.split('-').map(Number);
        return new Date(y, m - 1, d, 0, 0, 0);
    }
    const parsed = new Date(raw);
    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

export function formatArrivalInputValue(value, wardStr) {
    const d = parseArrivalDate(value);
    if (!d) return '';
    const pad = (n) => String(n).padStart(2, '0');
    const datePart = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    if (!isErWard(wardStr)) {
        return datePart;
    }
    return `${datePart}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function getRequiredDepartments(wardStr, requiresOr = false, requiresNicu = false, requiresHdu = false) {
    const base = ['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'];
    const ward = (wardStr || '').toLowerCase().trim();
    const isEr = ward === 'emergency room' || ward === 'er' || ward.includes('emergency');
    const isSurgOrtho = ward.includes('ortho') || ward.includes('surg');
    const isOB = ward.includes('ob');
    const isNicuWard = ward === 'nicu' || ward.includes('neonatal');
    const isOutpatient =
        ward.includes('outpatient') ||
        ward.includes('opd') ||
        ward.includes('hemodialysis') ||
        ward.includes('dialysis') ||
        ward.includes('hdu');

    if (isOutpatient) {
        return [...base, 'HDU'];
    }

    const depts = [...base];
    if (!isEr) {
        depts.push('Credit and Collection');
    }
    if (isSurgOrtho) {
        depts.push('OR');
    } else if (isOB) {
        depts.push('LR/DR');
    }

    if (!isEr) {
        if (requiresOr && !depts.includes('OR')) {
            depts.push('OR');
        }

        if ((isNicuWard || requiresNicu) && !depts.includes('NICU')) {
            depts.push('NICU');
        }

        if (requiresHdu && !depts.includes('HDU')) {
            depts.push('HDU');
        }
    }

    return depts;
}

export function departmentsMatch(targetDept = '', candidateDept = '') {
    const cleanTarget = (targetDept || '').toUpperCase().trim();
    const cleanD = (candidateDept || '').toUpperCase().trim();
    if (!cleanTarget || !cleanD) return false;
    if (cleanD === cleanTarget) return true;
    if (cleanTarget === 'CREDIT AND COLLECTION' && (cleanD.includes('CREDIT') || cleanD.includes('COLLECT'))) return true;
    if (cleanTarget === 'OR' && (cleanD === 'OR/LR/DR' || cleanD === 'OPERATING ROOM')) return true;
    if (cleanTarget === 'LR/DR' && (cleanD === 'OR/LR/DR' || cleanD === 'LR / DR' || cleanD === 'LR' || cleanD === 'DR' || cleanD === 'DELIVERY ROOM')) return true;
    if (cleanTarget === 'HDU' && (cleanD === 'HDU' || cleanD === 'CKD' || cleanD === 'DIALYSIS' || cleanD === 'DIALYSIS UNIT' || cleanD === 'HEMODIALYSIS')) return true;
    if (cleanTarget === 'CARDIO PULMO' && (cleanD.includes('CARDIO') || cleanD.includes('ECG'))) return true;
    if (cleanTarget === 'NICU' && (cleanD === 'NICU' || cleanD === 'NICU WARD' || cleanD.includes('NEONATAL'))) return true;
    if (cleanTarget === 'CSR' && (cleanD.includes('CSR') || cleanD.includes('SUPPLIES'))) return true;
    if (cleanTarget === 'LABORATORY' && cleanD.includes('LAB')) return true;
    if (cleanTarget === 'RADIOLOGY' && (cleanD.includes('RADIO') || cleanD.includes('XRAY'))) return true;
    if (cleanTarget === 'PHARMACY' && cleanD.includes('PHARM')) return true;
    return false;
}

export function isDepartmentCleared(clearedDepartments = [], targetDept = '') {
    return (clearedDepartments || []).some((d) => departmentsMatch(targetDept, d));
}

export function findDepartmentRemark(pendingRemarks = [], targetDept = '') {
    return (pendingRemarks || []).find((r) => departmentsMatch(targetDept, r?.department)) || null;
}
