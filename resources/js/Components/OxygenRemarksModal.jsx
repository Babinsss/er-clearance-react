import Modal from '@/Components/Modal';

export default function OxygenRemarksModal({ show, oxygenRemarks, onChangeRemarks, onCancel, onSave }) {
    return (
        <Modal
            show={show}
            onClose={onSave}
            maxWidth="md"
            zIndexClass="z-[400]"
        >
            <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between">
                <h3 className="text-lg font-bold text-slate-800">Oxygen Remarks</h3>
                <button
                    type="button"
                    aria-label="Close modal"
                    onClick={onSave}
                    className="text-slate-400 hover:text-slate-600 p-1 rounded-lg transition-colors"
                >
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
            <div className="p-6">
                <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                    Provide notes for Cardio Pulmo
                </label>
                <textarea
                    rows="4"
                    value={oxygenRemarks}
                    onChange={(e) => onChangeRemarks(e.target.value)}
                    placeholder="e.g., Used 1 tank for 4 hours..."
                    className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 resize-none"
                    autoFocus
                />
                <div className="mt-4 flex justify-end gap-3">
                    <button
                        type="button"
                        onClick={onCancel}
                        className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={onSave}
                        className="px-4 py-2 text-sm font-bold bg-teal-600 text-white hover:bg-teal-700 rounded-lg shadow-sm transition-colors"
                    >
                        Save Notes
                    </button>
                </div>
            </div>
        </Modal>
    );
}
