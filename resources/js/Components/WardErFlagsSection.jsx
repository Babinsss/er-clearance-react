export default function WardErFlagsSection({
    form,
    setForm,
    onOxygenToggle,
    radioPrefix = '',
    procedureInputId = 'er-procedure-type',
    containerClassName = 'bg-slate-50 p-4 rounded-lg border border-slate-200 space-y-4',
}) {
    const fieldName = (base) => (radioPrefix ? `${radioPrefix}_${base}` : base);

    return (
        <div className={containerClassName}>
            <div>
                <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                    Is this an OECB Patient? <span className="text-rose-500 text-sm">*</span>
                </label>
                <div className="flex gap-6">
                    <label className="flex items-center space-x-2 cursor-pointer">
                        <input
                            type="radio"
                            name={fieldName('is_oecb')}
                            value="Yes"
                            checked={form.is_oecb === 'Yes'}
                            onChange={(e) => setForm({ ...form, is_oecb: e.target.value, is_for_procedure: '', procedure_type: '' })}
                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                            required
                        />
                        <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                    </label>
                    <label className="flex items-center space-x-2 cursor-pointer">
                        <input
                            type="radio"
                            name={fieldName('is_oecb')}
                            value="No"
                            checked={form.is_oecb === 'No'}
                            onChange={(e) => setForm({ ...form, is_oecb: e.target.value })}
                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                            required
                        />
                        <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                    </label>
                </div>
            </div>

            {form.is_oecb === 'No' && (
                <div className="pt-3 border-t border-slate-200 space-y-3">
                    <div>
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                            Is this for Procedure? <span className="text-rose-500 text-sm">*</span>
                        </label>
                        <div className="flex gap-6">
                            <label className="flex items-center space-x-2 cursor-pointer">
                                <input
                                    type="radio"
                                    name={fieldName('is_for_procedure')}
                                    value="Yes"
                                    checked={form.is_for_procedure === 'Yes'}
                                    onChange={(e) => setForm({ ...form, is_for_procedure: e.target.value })}
                                    className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                    required
                                />
                                <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                            </label>
                            <label className="flex items-center space-x-2 cursor-pointer">
                                <input
                                    type="radio"
                                    name={fieldName('is_for_procedure')}
                                    value="No"
                                    checked={form.is_for_procedure === 'No'}
                                    onChange={(e) => setForm({ ...form, is_for_procedure: e.target.value, procedure_type: '' })}
                                    className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                    required
                                />
                                <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                            </label>
                        </div>
                    </div>

                    {form.is_for_procedure === 'Yes' && (
                        <div>
                            <label htmlFor={procedureInputId} className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1.5">
                                Type of Procedure <span className="text-rose-500">*</span>
                            </label>
                            <input
                                id={procedureInputId}
                                type="text"
                                maxLength={255}
                                value={form.procedure_type}
                                onChange={(e) => setForm({ ...form, procedure_type: e.target.value })}
                                placeholder="e.g. Suturing, I&D, Cast Application..."
                                className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                required
                            />
                        </div>
                    )}
                </div>
            )}

            <div className="pt-3 border-t border-slate-200">
                <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                    Has Oxygen Charges? <span className="text-rose-500 text-sm">*</span>
                </label>
                <div className="flex gap-6">
                    <label className="flex items-center space-x-2 cursor-pointer">
                        <input
                            type="radio"
                            name={fieldName('has_oxygen')}
                            value="Yes"
                            checked={form.has_oxygen === 'Yes'}
                            onChange={onOxygenToggle}
                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                            required
                        />
                        <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                    </label>
                    <label className="flex items-center space-x-2 cursor-pointer">
                        <input
                            type="radio"
                            name={fieldName('has_oxygen')}
                            value="No"
                            checked={form.has_oxygen === 'No'}
                            onChange={onOxygenToggle}
                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                            required
                        />
                        <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                    </label>
                </div>

                {form.has_oxygen === 'Yes' && form.oxygen_remarks && (
                    <div className="mt-3 text-xs font-medium text-sky-800 bg-sky-50 p-2.5 rounded border border-sky-200 italic line-clamp-2">
                        "{form.oxygen_remarks}"
                    </div>
                )}
            </div>
        </div>
    );
}
