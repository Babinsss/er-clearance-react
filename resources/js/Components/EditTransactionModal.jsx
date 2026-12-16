import Modal from '@/Components/Modal';
import { formatArrivalInputValue, isErWard, supportsAdditionalClearance } from '@/utils/clearanceRouting';

export default function EditTransactionModal({
    editingPatient,
    form,
    setForm,
    wardOptions = [],
    isSaving = false,
    formErrors = {},
    onClose,
    onSubmit,
    badgeLabel = 'Patient Routing Edit',
    zIndexClass = 'z-[150]',
    radioPrefix = 'edit',
    showFieldHints = false,
}) {
    return (
        <Modal
            show={Boolean(editingPatient)}
            onClose={() => { if (!isSaving) onClose(); }}
            closeable={!isSaving}
            maxWidth="2xl"
            zIndexClass={zIndexClass}
            panelClassName="rounded-2xl max-h-[90vh] flex flex-col"
        >
            {editingPatient && (
                <>
                    <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center shrink-0">
                        <div>
                            <div className="flex items-center space-x-2">
                                <span className="text-[11px] font-black uppercase tracking-wider text-amber-800 bg-amber-100 px-2 py-0.5 rounded border border-amber-300">
                                    {badgeLabel}
                                </span>
                                <span className="font-mono text-xs text-slate-500">
                                    Enc: {editingPatient.enccode}
                                </span>
                            </div>
                            <h3 className="text-lg font-extrabold text-slate-900 mt-0.5">
                                Edit Routed Patient Details
                            </h3>
                        </div>
                        <button
                            type="button"
                            aria-label="Close modal"
                            onClick={onClose}
                            disabled={isSaving}
                            className="text-slate-400 hover:text-rose-500 transition-colors p-1 disabled:opacity-50"
                        >
                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                        </button>
                    </div>

                    <form onSubmit={onSubmit} className="p-6 space-y-4 overflow-y-auto flex-1">
                        {Object.keys(formErrors).length > 0 && (
                            <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-semibold text-rose-800">
                                Please review the highlighted validation errors below before saving.
                            </div>
                        )}

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    Patient Full Name <span className="text-rose-500">*</span>
                                </label>
                                <input
                                    type="text"
                                    value={form.patient_name}
                                    onChange={(e) => setForm({ ...form, patient_name: e.target.value })}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 focus:ring-teal-500 focus:border-teal-500 uppercase"
                                    required
                                />
                                {formErrors.patient_name && <p className="text-xs text-rose-600 mt-1 font-medium">{formErrors.patient_name}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    Hospital Number <span className="text-rose-500">*</span>
                                </label>
                                <input
                                    type="text"
                                    value={form.hospital_number}
                                    onChange={(e) => setForm({ ...form, hospital_number: e.target.value })}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono text-slate-800 focus:ring-teal-500 focus:border-teal-500 uppercase"
                                    required
                                />
                                {formErrors.hospital_number && <p className="text-xs text-rose-600 mt-1 font-medium">{formErrors.hospital_number}</p>}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    Originating Room / Ward <span className="text-rose-500">*</span>
                                </label>
                                <select
                                    value={form.room_ward}
                                    onChange={(e) => {
                                        const nextWard = e.target.value;
                                        setForm((prev) => ({
                                            ...prev,
                                            room_ward: nextWard,
                                            arrival_datetime: formatArrivalInputValue(prev.arrival_datetime, nextWard),
                                        }));
                                    }}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-bold text-slate-700 focus:ring-teal-500 focus:border-teal-500"
                                    required
                                >
                                    {wardOptions.map((w, idx) => (
                                        <option key={idx} value={w}>{w}</option>
                                    ))}
                                </select>
                                {showFieldHints && (
                                    <p className="text-[11px] text-slate-500 mt-1">
                                        Changing ward dynamically recalculates required clearance stations.
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    {isErWard(form.room_ward) ? 'Arrival Date & Time' : 'Date Admitted'}
                                </label>
                                <input
                                    type={isErWard(form.room_ward) ? 'datetime-local' : 'date'}
                                    value={form.arrival_datetime}
                                    onChange={(e) => setForm({ ...form, arrival_datetime: e.target.value })}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500"
                                />
                                {formErrors.arrival_datetime && <p className="text-xs text-rose-600 mt-1 font-medium">{formErrors.arrival_datetime}</p>}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    Patient Disposition
                                </label>
                                <select
                                    value={form.disposition}
                                    onChange={(e) => setForm({ ...form, disposition: e.target.value })}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500"
                                >
                                    <option value="">Select disposition...</option>
                                    <option value="Improved">Improved</option>
                                    <option value="HAMA">HAMA</option>
                                    <option value="Transferred">Transferred</option>
                                    <option value="Absconded">Absconded</option>
                                    <option value="Died">Died</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-1">
                                    Overall Clearance Status
                                </label>
                                <select
                                    value={form.overall_status}
                                    onChange={(e) => setForm({ ...form, overall_status: e.target.value })}
                                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-bold focus:ring-teal-500 focus:border-teal-500"
                                    required
                                >
                                    <option value="Routing in Progress">Routing in Progress</option>
                                    <option value="Cleared">Cleared (Override)</option>
                                    <option value="Cancelled">Cancelled</option>
                                    <option value="Archived">Archived</option>
                                </select>
                                {showFieldHints && (
                                    <p className="text-[11px] text-slate-500 mt-1">
                                        Status overrides prompt for confirmation before applying.
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="bg-slate-50 p-4 rounded-xl border border-slate-200 space-y-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-2">
                                    Is this an OECB Patient?
                                </label>
                                <div className="flex gap-6">
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name={`${radioPrefix}_is_oecb`}
                                            checked={form.is_oecb === true}
                                            onChange={() => setForm({ ...form, is_oecb: true })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                        />
                                        <span className="text-sm font-bold text-slate-700">Yes (OECB)</span>
                                    </label>
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name={`${radioPrefix}_is_oecb`}
                                            checked={form.is_oecb === false}
                                            onChange={() => setForm({ ...form, is_oecb: false })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                        />
                                        <span className="text-sm font-bold text-slate-700">No</span>
                                    </label>
                                </div>
                            </div>

                            <div className="pt-3 border-t border-slate-200">
                                <label className="block text-xs font-bold text-slate-600 uppercase mb-2">
                                    Has Oxygen Charges?
                                </label>
                                <div className="flex gap-6">
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name={`${radioPrefix}_has_oxygen`}
                                            checked={form.has_oxygen === true}
                                            onChange={() => setForm({ ...form, has_oxygen: true })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                        />
                                        <span className="text-sm font-bold text-slate-700">Yes</span>
                                    </label>
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name={`${radioPrefix}_has_oxygen`}
                                            checked={form.has_oxygen === false}
                                            onChange={() => setForm({ ...form, has_oxygen: false, oxygen_remarks: '' })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                        />
                                        <span className="text-sm font-bold text-slate-700">No</span>
                                    </label>
                                </div>

                                {form.has_oxygen && (
                                    <div className="mt-3">
                                        <label className="block text-xs font-bold text-slate-600 uppercase tracking-wide mb-1">
                                            Oxygen Remarks (Notes for Cardio Pulmo)
                                        </label>
                                        <textarea
                                            rows="2"
                                            value={form.oxygen_remarks}
                                            onChange={(e) => setForm({ ...form, oxygen_remarks: e.target.value })}
                                            placeholder="e.g. Used 1 tank for 4 hours..."
                                            className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500"
                                        ></textarea>
                                    </div>
                                )}
                            </div>

                            {supportsAdditionalClearance(form.room_ward) && (
                                <div className="pt-3 border-t border-slate-200">
                                    <label className="block text-xs font-bold text-slate-600 uppercase mb-2">
                                        Additional Clearance Stations
                                    </label>
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <button
                                            type="button"
                                            aria-pressed={Boolean(form.requires_or)}
                                            onClick={() => setForm({ ...form, requires_or: !form.requires_or })}
                                            className={`flex items-center justify-between px-3 py-2.5 rounded-lg border text-left transition-colors ${
                                                form.requires_or
                                                    ? 'bg-teal-50 border-teal-500 text-teal-900 ring-1 ring-teal-500'
                                                    : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                            }`}
                                        >
                                            <div>
                                                <div className="text-xs font-extrabold uppercase">Clear in OR</div>
                                                <div className="text-[11px] text-slate-500">Operating Room clearance</div>
                                            </div>
                                            <span className={`text-[11px] font-black px-2 py-0.5 rounded ${form.requires_or ? 'bg-teal-600 text-white' : 'bg-slate-200 text-slate-600'}`}>
                                                {form.requires_or ? 'ON' : 'OFF'}
                                            </span>
                                        </button>

                                        <button
                                            type="button"
                                            aria-pressed={Boolean(form.requires_nicu)}
                                            onClick={() => setForm({ ...form, requires_nicu: !form.requires_nicu })}
                                            className={`flex items-center justify-between px-3 py-2.5 rounded-lg border text-left transition-colors ${
                                                form.requires_nicu
                                                    ? 'bg-sky-50 border-sky-500 text-sky-900 ring-1 ring-sky-500'
                                                    : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                            }`}
                                        >
                                            <div>
                                                <div className="text-xs font-extrabold uppercase">Baby · NICU Clearance</div>
                                                <div className="text-[11px] text-slate-500">Requires NICU clearance</div>
                                            </div>
                                            <span className={`text-[11px] font-black px-2 py-0.5 rounded ${form.requires_nicu ? 'bg-sky-600 text-white' : 'bg-slate-200 text-slate-600'}`}>
                                                {form.requires_nicu ? 'ON' : 'OFF'}
                                            </span>
                                        </button>

                                        <button
                                            type="button"
                                            aria-pressed={Boolean(form.requires_hdu)}
                                            onClick={() => setForm({ ...form, requires_hdu: !form.requires_hdu })}
                                            className={`flex items-center justify-between px-3 py-2.5 rounded-lg border text-left transition-colors ${
                                                form.requires_hdu
                                                    ? 'bg-indigo-50 border-indigo-500 text-indigo-900 ring-1 ring-indigo-500'
                                                    : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                            }`}
                                        >
                                            <div>
                                                <div className="text-xs font-extrabold uppercase">Clear in HDU</div>
                                                <div className="text-[11px] text-slate-500">Hemodialysis Unit clearance</div>
                                            </div>
                                            <span className={`text-[11px] font-black px-2 py-0.5 rounded ${form.requires_hdu ? 'bg-indigo-600 text-white' : 'bg-slate-200 text-slate-600'}`}>
                                                {form.requires_hdu ? 'ON' : 'OFF'}
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="pt-4 flex justify-end gap-3 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={onClose}
                                className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={isSaving}
                                className="px-5 py-2 text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 disabled:bg-slate-400 rounded-lg shadow-sm transition-colors flex items-center space-x-2"
                            >
                                {isSaving ? (
                                    <>
                                        <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                        <span>Saving Changes...</span>
                                    </>
                                ) : (
                                    <>
                                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M5 13l4 4L19 7"></path></svg>
                                        <span>Save Changes</span>
                                    </>
                                )}
                            </button>
                        </div>
                    </form>
                </>
            )}
        </Modal>
    );
}
