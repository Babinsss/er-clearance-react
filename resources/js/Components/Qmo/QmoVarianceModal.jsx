import { useState, useEffect } from 'react';
import { DialogTitle } from '@headlessui/react';
import Modal from '@/Components/Modal';

export default function QmoVarianceModal({
    show,
    initialData = null,
    options = { categories: [], severities: [], statuses: [] },
    departments = [],
    onClose,
    onSaved,
}) {
    const isEditing = Boolean(initialData?.id);

    const [form, setForm] = useState({
        enccode: '',
        hospital_number: '',
        patient_name: '',
        room_ward: '',
        department: '',
        category: 'SLA Breach',
        severity: 'Medium',
        status: 'Open',
        summary: '',
        root_cause: '',
        corrective_action: '',
        assigned_to: '',
        due_date: '',
        resolution_notes: '',
    });
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (!show) return;
        setError('');
        setForm({
            enccode: initialData?.enccode || '',
            hospital_number: initialData?.hospital_number || '',
            patient_name: initialData?.patient_name || '',
            room_ward: initialData?.room_ward || '',
            department: initialData?.department || '',
            category: initialData?.category || options.categories[0] || 'SLA Breach',
            severity: initialData?.severity || 'Medium',
            status: initialData?.status || 'Open',
            summary: initialData?.summary || '',
            root_cause: initialData?.root_cause || '',
            corrective_action: initialData?.corrective_action || '',
            assigned_to: initialData?.assigned_to || '',
            due_date: initialData?.due_date || '',
            resolution_notes: initialData?.resolution_notes || '',
        });
    }, [show, initialData, options.categories]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!form.summary.trim()) {
            setError('Variance summary is required before saving.');
            return;
        }
        setSaving(true);
        setError('');
        try {
            const payload = {
                ...form,
                due_date: form.due_date || null,
            };
            let res;
            if (isEditing) {
                res = await window.axios.patch(`/qmo/variances/${initialData.id}`, payload);
            } else {
                res = await window.axios.post('/qmo/variances', payload);
            }
            onSaved(res.data.variance, isEditing);
            onClose();
        } catch (err) {
            const msg = err.response?.data?.message || 'Unable to save CAPA variance record.';
            setError(msg);
        } finally {
            setSaving(false);
        }
    };

    const summaryInvalid = Boolean(error && !form.summary.trim());

    return (
        <Modal show={show} onClose={() => { if (!saving) onClose(); }} maxWidth="2xl">
            <form onSubmit={handleSubmit} className="p-6 space-y-5">
                <div className="flex items-start justify-between gap-4 border-b border-slate-200 pb-3.5">
                    <div>
                        <DialogTitle as="h3" className="text-base font-bold text-slate-900">
                            {isEditing ? `Edit CAPA Variance (${initialData.reference_code})` : 'Log Quality Variance / CAPA'}
                        </DialogTitle>
                        <p className="text-xs text-slate-600 mt-0.5">
                            QMO-owned corrective action record. Never modifies patient clearance routing or status.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={saving}
                        aria-label="Close modal"
                        className="text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-lg text-xs font-bold px-2.5 py-1.5 min-h-[32px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                    >
                        Close
                    </button>
                </div>

                {error && (
                    <div
                        id="qmo-variance-form-error"
                        role="alert"
                        className="rounded-lg bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs font-bold text-rose-900"
                    >
                        {error}
                    </div>
                )}

                {/* Section 1: Classification */}
                <div className="space-y-3">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                        Classification &amp; Responsible Unit
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label htmlFor="qmo-modal-category" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Category
                            </label>
                            <select
                                id="qmo-modal-category"
                                value={form.category}
                                onChange={(e) => setForm({ ...form, category: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            >
                                {options.categories.map((c) => (
                                    <option key={c} value={c}>{c}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-severity" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Severity
                            </label>
                            <select
                                id="qmo-modal-severity"
                                value={form.severity}
                                onChange={(e) => setForm({ ...form, severity: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            >
                                {options.severities.map((s) => (
                                    <option key={s} value={s}>{s}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-status" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Status
                            </label>
                            <select
                                id="qmo-modal-status"
                                value={form.status}
                                onChange={(e) => setForm({ ...form, status: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            >
                                {options.statuses.map((st) => (
                                    <option key={st} value={st}>{st}</option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div>
                        <label htmlFor="qmo-modal-department" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                            Responsible Unit / Department
                        </label>
                        <input
                            id="qmo-modal-department"
                            type="text"
                            list="qmo-dept-list"
                            value={form.department}
                            onChange={(e) => setForm({ ...form, department: e.target.value })}
                            placeholder="e.g. Pharmacy, Laboratory, ER..."
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        />
                        <datalist id="qmo-dept-list">
                            {departments.map((d) => (
                                <option key={d} value={d} />
                            ))}
                        </datalist>
                    </div>
                </div>

                {/* Section 2: Linked Patient / Encounter */}
                <div className="space-y-3 pt-4 border-t border-slate-100">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                        Linked Patient &amp; Encounter (Optional)
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="qmo-modal-patient-name" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Patient Name
                            </label>
                            <input
                                id="qmo-modal-patient-name"
                                type="text"
                                value={form.patient_name}
                                onChange={(e) => setForm({ ...form, patient_name: e.target.value })}
                                placeholder="DELA CRUZ, JUAN"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-ward" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Ward / Unit
                            </label>
                            <input
                                id="qmo-modal-ward"
                                type="text"
                                value={form.room_ward}
                                onChange={(e) => setForm({ ...form, room_ward: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="qmo-modal-enccode" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Encounter Code
                            </label>
                            <input
                                id="qmo-modal-enccode"
                                type="text"
                                value={form.enccode}
                                onChange={(e) => setForm({ ...form, enccode: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-mono text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-hospital-number" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Hospital #
                            </label>
                            <input
                                id="qmo-modal-hospital-number"
                                type="text"
                                value={form.hospital_number}
                                onChange={(e) => setForm({ ...form, hospital_number: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-mono text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                    </div>
                </div>

                {/* Section 3: Root Cause & CAPA Plan */}
                <div className="space-y-3 pt-4 border-t border-slate-100">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                        Root Cause &amp; CAPA Plan
                    </div>
                    <div>
                        <label htmlFor="qmo-modal-summary" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                            Variance Summary <span className="text-rose-600">*</span>
                        </label>
                        <input
                            id="qmo-modal-summary"
                            type="text"
                            required
                            maxLength={255}
                            aria-invalid={summaryInvalid}
                            aria-describedby={error ? 'qmo-variance-form-error' : undefined}
                            value={form.summary}
                            onChange={(e) => setForm({ ...form, summary: e.target.value })}
                            placeholder="Brief factual summary of the delay or process variance"
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        />
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="qmo-modal-root-cause" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Root Cause Analysis
                            </label>
                            <textarea
                                id="qmo-modal-root-cause"
                                rows={3}
                                value={form.root_cause}
                                onChange={(e) => setForm({ ...form, root_cause: e.target.value })}
                                placeholder="Why did this variance occur?"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-capa" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Corrective / Preventive Action (CAPA)
                            </label>
                            <textarea
                                id="qmo-modal-capa"
                                rows={3}
                                value={form.corrective_action}
                                onChange={(e) => setForm({ ...form, corrective_action: e.target.value })}
                                placeholder="Agreed action to prevent recurrence"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label htmlFor="qmo-modal-assigned-to" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Assigned Follow-Up Owner
                            </label>
                            <input
                                id="qmo-modal-assigned-to"
                                type="text"
                                value={form.assigned_to}
                                onChange={(e) => setForm({ ...form, assigned_to: e.target.value })}
                                placeholder="Unit Head / Supervisor name"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                        <div>
                            <label htmlFor="qmo-modal-due-date" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Target Due Date
                            </label>
                            <input
                                id="qmo-modal-due-date"
                                type="date"
                                value={form.due_date}
                                onChange={(e) => setForm({ ...form, due_date: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                    </div>

                    {(form.status === 'Resolved' || form.status === 'Closed' || form.resolution_notes) && (
                        <div>
                            <label htmlFor="qmo-modal-resolution" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Resolution / Verification Notes
                            </label>
                            <textarea
                                id="qmo-modal-resolution"
                                rows={2}
                                value={form.resolution_notes}
                                onChange={(e) => setForm({ ...form, resolution_notes: e.target.value })}
                                placeholder="Verification evidence before closing"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>
                    )}
                </div>

                <div className="flex justify-end gap-2.5 pt-4 border-t border-slate-100">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={saving}
                        className="px-4 py-2 min-h-[36px] rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        disabled={saving}
                        className="px-4 py-2 min-h-[36px] rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider disabled:opacity-50 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                    >
                        {saving ? 'Saving...' : isEditing ? 'Save Changes' : 'Create Variance'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
