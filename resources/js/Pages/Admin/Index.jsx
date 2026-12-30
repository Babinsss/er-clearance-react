import { useState, useEffect, useRef, useMemo } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import PortalLayout from '@/Layouts/PortalLayout';
import TurnaroundChart from '@/Components/TurnaroundChart'; // <-- IMPORTED CHART
import Modal from '@/Components/Modal';
import ConfirmDialog from '@/Components/ConfirmDialog';
import EditTransactionModal from '@/Components/EditTransactionModal';
import DischargeSlipPanel from '@/Components/Discharge/DischargeSlipPanel';
import IctOperationsPanel from '@/Components/Admin/IctOperationsPanel';
import IctLogsPanel from '@/Components/Admin/IctLogsPanel';
import { formatArrivalInputValue } from '@/utils/clearanceRouting';

const MONTH_OPTIONS = [
    { value: '01', label: 'January' },
    { value: '02', label: 'February' },
    { value: '03', label: 'March' },
    { value: '04', label: 'April' },
    { value: '05', label: 'May' },
    { value: '06', label: 'June' },
    { value: '07', label: 'July' },
    { value: '08', label: 'August' },
    { value: '09', label: 'September' },
    { value: '10', label: 'October' },
    { value: '11', label: 'November' },
    { value: '12', label: 'December' },
];

function isNationalHoliday(holiday) {
    return holiday?.created_by === 'System (PH National)';
}

function formatHolidayDisplay(dateStr) {
    if (!dateStr || !/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) {
        return { dateLabel: dateStr || '—', weekday: '' };
    }
    const [year, month, day] = dateStr.split('-').map(Number);
    const dt = new Date(Date.UTC(year, month - 1, day, 12, 0, 0));
    return {
        dateLabel: dt.toLocaleDateString('en-US', {
            month: 'short',
            day: '2-digit',
            year: 'numeric',
            timeZone: 'UTC',
        }),
        weekday: dt.toLocaleDateString('en-US', {
            weekday: 'short',
            timeZone: 'UTC',
        }),
    };
}

const VALID_ADMIN_TABS = ['analytics', 'patients', 'discharge_slips', 'staff', 'departments', 'holidays', 'operations', 'logs'];

export default function AdminDashboard({ auth, staff = [], departments = [], ihomisWards = [], holidays = [], transactions = [], systemHealth = null, announcement = null }) {
    const { ictDemo } = usePage().props;
    const isDemoActive = Boolean(ictDemo?.active);
    const isDemoMaintenanceActive = Boolean(isDemoActive && ictDemo?.maintenance?.active);
    const demoRenderKey = isDemoActive ? `demo-${ictDemo?.version ?? 0}` : 'live';
    const [isTogglingDemo, setIsTogglingDemo] = useState(false);

    // Default to analytics tab so the chart is the first thing the Admin sees
    const [activeTab, setActiveTab] = useState(() => {
        if (typeof window === 'undefined') return 'analytics';
        const requested = new URLSearchParams(window.location.search).get('tab');
        return VALID_ADMIN_TABS.includes(requested) ? requested : 'analytics';
    });
    const [searchTerms, setSearchTerms] = useState({
        patients: '',
        staff: '',
        departments: '',
        holidays: '',
    });
    const [toast, setToast] = useState(null);
    const [patientFilter, setPatientFilter] = useState('all');
    const [patientWardFilter, setPatientWardFilter] = useState('all');
    const [patientFlagFilter, setPatientFlagFilter] = useState('all');
    const [staffFilter, setStaffFilter] = useState('all'); // 'all', 'online', 'offline'
    const [staffDeptFilter, setStaffDeptFilter] = useState('all');
    const [deptCategoryFilter, setDeptCategoryFilter] = useState('all');
    const [confirmState, setConfirmState] = useState(null);
    const [isConfirmRunning, setIsConfirmRunning] = useState(false);
    const [printingF07, setPrintingF07] = useState(null);
    const [preparingPrintEnccode, setPreparingPrintEnccode] = useState(null);
    const printSeqRef = useRef(0);
    const isFirstMount = useRef(true);
    const searchInputRef = useRef(null);
    const toastTimerRef = useRef(null);
    const printFallbackTimerRef = useRef(null);

    const handleEnterDemoMode = () => {
        if (isTogglingDemo) return;
        setIsTogglingDemo(true);
        router.post('/admin/demo/enable', {}, {
            preserveScroll: true,
            onSuccess: () => showToast('Demo mode enabled. Using isolated sample data.'),
            onError: () => showToast('Failed to enable demo mode.', true),
            onFinish: () => setIsTogglingDemo(false),
        });
    };

    const handleExitDemoMode = () => {
        if (isTogglingDemo) return;
        setIsTogglingDemo(true);
        router.post('/admin/demo/disable', {}, {
            preserveScroll: true,
            onSuccess: () => showToast('Exited demo mode. Back to live ICT data.'),
            onError: () => showToast('Failed to exit demo mode.', true),
            onFinish: () => setIsTogglingDemo(false),
        });
    };

    const handleResetDemoMode = () => {
        setConfirmState({
            title: 'Reset Demo Sandbox',
            message: 'Restore all sample patients, staff, departments, holidays, and discharge slips back to the initial demo dataset? Live hospital data is not affected.',
            confirmLabel: 'Reset Demo Data',
            tone: 'warning',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post('/admin/demo/reset', {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast('Demo sandbox reset to fresh sample data.');
                    },
                    onError: () => {
                        setConfirmState(null);
                        showToast('Failed to reset demo sandbox.', true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const activeSearchTerm = searchTerms[activeTab] || '';
    const updateActiveSearchTerm = (value) => {
        setSearchTerms((prev) => ({
            ...prev,
            [activeTab]: value,
        }));
    };
    
    const activeUsersCount = staff.filter(u => u.is_online).length;

    // Staff State
    const [isAddUserModalOpen, setIsAddUserModalOpen] = useState(false);
    const [newUserForm, setNewUserForm] = useState({ name: '', email: '', department: 'ICT / Admin', password: '', password_confirmation: '' });
    const [userErrors, setUserErrors] = useState({});
    const [isSavingUser, setIsSavingUser] = useState(false);
    const [editingUser, setEditingUser] = useState(null);
    const [editForm, setEditForm] = useState({ name: '', email: '', department: '', password: '' });

    // Department State
    const [isDeptModalOpen, setIsDeptModalOpen] = useState(false);
    const [editingDept, setEditingDept] = useState(null);
    const [deptForm, setDeptForm] = useState({ name: '', category: 'Ward', ihomis_ward_codes: [], is_24_7: true, open_time: '', close_time: '' });
    const [deptErrors, setDeptErrors] = useState({});
    const [isSavingDept, setIsSavingDept] = useState(false);

    // Holiday State
    const todayLocal = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });
    const currentYear = todayLocal.slice(0, 4);
    const [holidayYearFilter, setHolidayYearFilter] = useState(() =>
        holidays.some((h) => (h.holiday_date || '').startsWith(currentYear)) ? currentYear : 'all'
    );
    const [holidayMonthFilter, setHolidayMonthFilter] = useState('all');
    const [holidayScopeFilter, setHolidayScopeFilter] = useState('all'); // 'all' | 'upcoming' | 'national' | 'local'
    const [isHolidayModalOpen, setIsHolidayModalOpen] = useState(false);
    const [holidayForm, setHolidayForm] = useState({ holiday_date: '', name: '' });
    const [holidayErrors, setHolidayErrors] = useState({});
    const [isSavingHoliday, setIsSavingHoliday] = useState(false);

    // Patient Edit State
    const [editingPatient, setEditingPatient] = useState(null);
    const [patientEditForm, setPatientEditForm] = useState({
        hospital_number: '',
        patient_name: '',
        room_ward: '',
        arrival_datetime: '',
        disposition: '',
        overall_status: 'Routing in Progress',
        is_oecb: false,
        has_oxygen: false,
        oxygen_remarks: '',
        requires_or: false,
        requires_nicu: false,
        requires_hdu: false,
    });
    const [isSavingPatient, setIsSavingPatient] = useState(false);

    // Undo Clearance State
    const [undoClearanceTarget, setUndoClearanceTarget] = useState(null);
    const [undoSelectedDepts, setUndoSelectedDepts] = useState([]);
    const [isUndoingClearance, setIsUndoingClearance] = useState(false);
    const [undoClearanceError, setUndoClearanceError] = useState('');

    // Database Search Debounce when on patients tab (finds archived records from whole database)
    useEffect(() => {
        if (isFirstMount.current) {
            isFirstMount.current = false;
            return;
        }

        if (activeTab !== 'patients') return;

        const patientsTerm = (searchTerms.patients || '').trim();
        const timer = setTimeout(() => {
            router.get('/admin',
                patientsTerm ? { search: patientsTerm } : {},
                { preserveState: true, preserveScroll: true, only: ['transactions'] }
            );
        }, 350);

        return () => clearTimeout(timer);
    }, [searchTerms.patients, activeTab]);

    // Auto-refresh every 15s when visible, idle, and viewing live data tabs
    useEffect(() => {
        const hasOpenModal = Boolean(
            isAddUserModalOpen
            || editingUser
            || isDeptModalOpen
            || isHolidayModalOpen
            || editingPatient
            || undoClearanceTarget
            || confirmState
        );
        const isLiveTab = ['analytics', 'patients', 'staff', 'departments', 'holidays'].includes(activeTab);

        const reloadLiveData = () => {
            if (document.hidden || hasOpenModal || !isLiveTab) return;
            router.reload({
                only: ['staff', 'transactions', 'holidays'],
                preserveScroll: true,
                preserveState: true,
            });
        };

        const pollInterval = setInterval(reloadLiveData, 15000);
        const handleVisibilityChange = () => {
            if (!document.hidden) {
                reloadLiveData();
            }
        };
        document.addEventListener('visibilitychange', handleVisibilityChange);

        return () => {
            clearInterval(pollInterval);
            document.removeEventListener('visibilitychange', handleVisibilityChange);
        };
    }, [
        activeTab,
        isAddUserModalOpen,
        editingUser,
        isDeptModalOpen,
        isHolidayModalOpen,
        editingPatient,
        undoClearanceTarget,
        confirmState,
    ]);

    useEffect(() => {
        setIsAddUserModalOpen(false);
        setEditingUser(null);
        setIsDeptModalOpen(false);
        setIsHolidayModalOpen(false);
        setEditingPatient(null);
        setUndoClearanceTarget(null);
        setConfirmState(null);
    }, [isDemoActive, ictDemo?.version]);

    useEffect(() => {
        const handleSlashShortcut = (event) => {
            if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
            if (isAddUserModalOpen || editingUser || isDeptModalOpen || isHolidayModalOpen || editingPatient || undoClearanceTarget || confirmState) return;
            const target = event.target;
            if (target && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable)) {
                return;
            }
            if (activeTab !== 'analytics' && activeTab !== 'discharge_slips' && activeTab !== 'operations' && activeTab !== 'logs') {
                event.preventDefault();
                searchInputRef.current?.focus();
            }
        };
        window.addEventListener('keydown', handleSlashShortcut);
        return () => window.removeEventListener('keydown', handleSlashShortcut);
    }, [activeTab, isAddUserModalOpen, editingUser, isDeptModalOpen, isHolidayModalOpen, editingPatient, confirmState]);

    const staffDeptOptions = [...new Set(staff.map((u) => (u.department || '').trim()).filter(Boolean))]
        .sort((a, b) => a.localeCompare(b));

    const staffTerm = (searchTerms.staff || '').trim().toLowerCase();
    const filteredStaff = staff.filter((user) => {
        const matchesSearch =
            !staffTerm ||
            (user.name || '').toLowerCase().includes(staffTerm) ||
            (user.department || '').toLowerCase().includes(staffTerm) ||
            (user.email || '').toLowerCase().includes(staffTerm) ||
            (user.last_ip_address || '').includes(staffTerm);

        if (!matchesSearch) return false;
        if (staffFilter === 'online' && !user.is_online) return false;
        if (staffFilter === 'offline' && user.is_online) return false;
        if (staffDeptFilter !== 'all' && user.department !== staffDeptFilter) return false;
        return true;
    });

    const hasActiveStaffFilters =
        staffFilter !== 'all' ||
        staffDeptFilter !== 'all' ||
        staffTerm !== '';

    const resetStaffFilters = () => {
        setStaffFilter('all');
        setStaffDeptFilter('all');
        setSearchTerms((prev) => ({ ...prev, staff: '' }));
    };

    const deptCategoryOrder = ['Ward', 'Cost Center', 'Management', 'System'];
    const deptCategoryOptions = [...new Set(departments.map((d) => (d.category || '').trim()).filter(Boolean))]
        .sort((a, b) => {
            const idxA = deptCategoryOrder.indexOf(a);
            const idxB = deptCategoryOrder.indexOf(b);
            if (idxA !== -1 && idxB !== -1) return idxA - idxB;
            if (idxA !== -1) return -1;
            if (idxB !== -1) return 1;
            return a.localeCompare(b);
        });

    const deptTerm = (searchTerms.departments || '').trim().toLowerCase();
    const filteredDepts = departments.filter((dept) => {
        const matchesSearch =
            !deptTerm ||
            (dept.name || '').toLowerCase().includes(deptTerm) ||
            (dept.category || '').toLowerCase().includes(deptTerm);

        if (!matchesSearch) return false;
        if (deptCategoryFilter !== 'all' && dept.category !== deptCategoryFilter) return false;
        return true;
    });

    const hasActiveDeptFilters =
        deptCategoryFilter !== 'all' ||
        deptTerm !== '';

    const resetDeptFilters = () => {
        setDeptCategoryFilter('all');
        setSearchTerms((prev) => ({ ...prev, departments: '' }));
    };

    const holidayYears = useMemo(() => {
        const set = new Set();
        holidays.forEach((h) => {
            if (h.holiday_date && h.holiday_date.length >= 4) {
                set.add(h.holiday_date.slice(0, 4));
            }
        });
        return Array.from(set).sort();
    }, [holidays]);

    const holidayTerm = (searchTerms.holidays || '').toLowerCase().trim();
    const filteredHolidays = useMemo(() => {
        return [...holidays]
            .sort((a, b) => (a.holiday_date || '').localeCompare(b.holiday_date || ''))
            .filter((h) => {
                const dateStr = h.holiday_date || '';
                if (holidayYearFilter !== 'all' && !dateStr.startsWith(`${holidayYearFilter}-`)) {
                    return false;
                }
                if (holidayMonthFilter !== 'all' && dateStr.slice(5, 7) !== holidayMonthFilter) {
                    return false;
                }
                if (holidayScopeFilter === 'upcoming' && dateStr < todayLocal) {
                    return false;
                }
                if (holidayScopeFilter === 'national' && !isNationalHoliday(h)) {
                    return false;
                }
                if (holidayScopeFilter === 'local' && isNationalHoliday(h)) {
                    return false;
                }
                if (holidayTerm) {
                    const formatted = formatHolidayDisplay(dateStr).dateLabel.toLowerCase();
                    return (
                        (h.name || '').toLowerCase().includes(holidayTerm) ||
                        dateStr.includes(holidayTerm) ||
                        formatted.includes(holidayTerm) ||
                        (h.created_by || '').toLowerCase().includes(holidayTerm)
                    );
                }
                return true;
            });
    }, [holidays, holidayYearFilter, holidayMonthFilter, holidayScopeFilter, holidayTerm, todayLocal]);

    const hasActiveHolidayFilters =
        holidayYearFilter !== 'all' ||
        holidayMonthFilter !== 'all' ||
        holidayScopeFilter !== 'all' ||
        holidayTerm !== '';

    const resetHolidayFilters = () => {
        setHolidayYearFilter('all');
        setHolidayMonthFilter('all');
        setHolidayScopeFilter('all');
        setSearchTerms((prev) => ({ ...prev, holidays: '' }));
    };

    const patientWardOptions = [...new Set(transactions.map((tx) => (tx.room_ward || '').trim()).filter(Boolean))]
        .sort((a, b) => a.localeCompare(b));

    const patientTerm = (searchTerms.patients || '').trim().toLowerCase();
    const filteredTransactions = transactions.filter((tx) => {
        const matchesSearch =
            !patientTerm ||
            (tx.patient_name || '').toLowerCase().includes(patientTerm) ||
            (tx.hospital_number || '').includes(patientTerm) ||
            (tx.enccode || '').toLowerCase().includes(patientTerm) ||
            (tx.room_ward || '').toLowerCase().includes(patientTerm);

        if (!matchesSearch) return false;
        if (patientFilter !== 'all' && tx.overall_status !== patientFilter) return false;
        if (patientWardFilter !== 'all' && (tx.room_ward || '') !== patientWardFilter) return false;
        if (patientFlagFilter === 'oecb' && !tx.is_oecb) return false;
        if (patientFlagFilter === 'oxygen' && !tx.has_oxygen) return false;
        if (patientFlagFilter === 'or' && !tx.requires_or) return false;
        if (patientFlagFilter === 'nicu' && !tx.requires_nicu) return false;
        if (patientFlagFilter === 'hdu' && !tx.requires_hdu) return false;
        return true;
    });

    const hasActivePatientFilters =
        patientFilter !== 'all' ||
        patientWardFilter !== 'all' ||
        patientFlagFilter !== 'all' ||
        patientTerm !== '';

    const resetPatientFilters = () => {
        setPatientFilter('all');
        setPatientWardFilter('all');
        setPatientFlagFilter('all');
        setSearchTerms((prev) => ({ ...prev, patients: '' }));
    };

    const activeRoutingCount = transactions.filter(t => t.overall_status === 'Routing in Progress').length;

    const showToast = (message, isError = false) => {
        if (toastTimerRef.current) {
            clearTimeout(toastTimerRef.current);
        }
        setToast({ text: message, isError });
        toastTimerRef.current = setTimeout(() => setToast(null), isError ? 4500 : 3000);
    };

    const handlePrintF07 = (enccode) => {
        clearTimeout(printFallbackTimerRef.current);
        printSeqRef.current += 1;
        setPreparingPrintEnccode(enccode);
        setPrintingF07({ enccode, seq: printSeqRef.current });
        printFallbackTimerRef.current = setTimeout(() => {
            setPreparingPrintEnccode(null);
        }, 6000);
    };

    useEffect(() => {
        return () => clearTimeout(printFallbackTimerRef.current);
    }, []);

    // --- PATIENT ROUTING HANDLERS ---
    const handleClearAllCostCenters = (id, name) => {
        setConfirmState({
            title: 'Auto-Clear All Cost Centers',
            message: `Automatically mark ALL required cost centers as CLEARED for ${name}?\n\nExisting cleared stations will keep their original timestamps, and all remaining pending stations will be cleared immediately.`,
            confirmLabel: 'Yes, Clear All Stations',
            tone: 'teal',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post(`/admin/transactions/${id}/clear-all`, {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`All cost centers for ${name} have been cleared.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to clear cost centers for ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const openUndoClearanceModal = (tx) => {
        setUndoClearanceTarget(tx);
        setUndoSelectedDepts(Array.isArray(tx.cleared_departments) ? [...tx.cleared_departments] : []);
        setUndoClearanceError('');
    };

    const toggleUndoDepartment = (dept) => {
        setUndoSelectedDepts((prev) => (
            prev.includes(dept) ? prev.filter((item) => item !== dept) : [...prev, dept]
        ));
    };

    const handleSubmitUndoClearance = (e) => {
        e.preventDefault();
        if (!undoClearanceTarget || undoSelectedDepts.length === 0) return;

        setIsUndoingClearance(true);
        setUndoClearanceError('');

        router.post(`/admin/transactions/${undoClearanceTarget.id}/undo-clearance`, {
            departments: undoSelectedDepts,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                const name = undoClearanceTarget.patient_name;
                setUndoClearanceTarget(null);
                setUndoSelectedDepts([]);
                showToast(`Clearance undone for ${name}.`);
            },
            onError: (errors) => {
                const msg = Object.values(errors || {}).flat().find(Boolean);
                setUndoClearanceError(msg || 'Failed to undo clearance.');
            },
            onFinish: () => setIsUndoingClearance(false),
        });
    };

    const handleCancelPatient = (id, name) => {
        setConfirmState({
            title: 'Cancel Clearance Routing',
            message: `Are you sure you want to CANCEL clearance routing for ${name}?\n\nThis will immediately remove the patient from all clinical cost center queues.`,
            confirmLabel: 'Yes, Cancel Routing',
            tone: 'warning',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post(`/admin/transactions/${id}/cancel`, {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Clearance routing for ${name} has been cancelled.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to cancel routing for ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const handleReactivatePatient = (id, name) => {
        setConfirmState({
            title: 'Re-activate Clearance Routing',
            message: `Re-activate clearance routing for ${name}?`,
            confirmLabel: 'Yes, Re-activate',
            tone: 'teal',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post(`/admin/transactions/${id}/reactivate`, {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Clearance routing for ${name} has been re-activated.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to re-activate routing for ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const handleDeletePatient = (id, name) => {
        setConfirmState({
            title: 'Delete Routing Record',
            message: `Permanently DELETE the routing record for ${name}?\n\nThis action cannot be undone.`,
            confirmLabel: 'Delete Permanently',
            tone: 'danger',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.delete(`/admin/transactions/${id}`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Routing record for ${name} has been permanently deleted.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to delete routing record for ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const openEditPatientModal = (tx) => {
        const targetWard = tx.room_ward || (departments.find(d => d.category === 'Ward')?.name || 'Emergency Room');
        const formattedArrival = formatArrivalInputValue(tx.arrival_datetime, targetWard);

        setEditingPatient(tx);
        setPatientEditForm({
            hospital_number: tx.hospital_number || '',
            patient_name: tx.patient_name || '',
            room_ward: targetWard,
            arrival_datetime: formattedArrival,
            disposition: tx.disposition || 'Improved',
            overall_status: tx.overall_status || 'Routing in Progress',
            is_oecb: Boolean(tx.is_oecb),
            has_oxygen: Boolean(tx.has_oxygen),
            oxygen_remarks: tx.oxygen_remarks || '',
            requires_or: Boolean(tx.requires_or),
            requires_nicu: Boolean(tx.requires_nicu),
            requires_hdu: Boolean(tx.requires_hdu),
        });
    };

    const handleUpdatePatient = (e) => {
        e.preventDefault();
        if (!editingPatient) return;
        setIsSavingPatient(true);

        router.put(`/admin/transactions/${editingPatient.id}`, {
            ...patientEditForm,
            is_oecb: Boolean(patientEditForm.is_oecb),
            has_oxygen: Boolean(patientEditForm.has_oxygen),
            oxygen_remarks: patientEditForm.has_oxygen ? patientEditForm.oxygen_remarks : null,
            requires_or: Boolean(patientEditForm.requires_or),
            requires_nicu: Boolean(patientEditForm.requires_nicu),
            requires_hdu: Boolean(patientEditForm.requires_hdu),
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setEditingPatient(null);
                showToast(`Patient record for ${patientEditForm.patient_name} updated successfully.`);
            },
            onError: (errs) => {
                const msg = Object.values(errs || {}).flat().find(Boolean);
                showToast(msg || 'Failed to update patient record. Please check inputs.', true);
            },
            onFinish: () => setIsSavingPatient(false),
        });
    };

    // --- STAFF HANDLERS ---
    const openAddUserModal = () => {
        setNewUserForm({ name: '', email: '', department: 'ICT / Admin', password: '', password_confirmation: '' });
        setUserErrors({});
        setIsAddUserModalOpen(true);
    };

    const handleCreateUser = (e) => {
        e.preventDefault();
        setUserErrors({});
        setIsSavingUser(true);
        router.post('/admin/users', newUserForm, {
            preserveScroll: true,
            onSuccess: () => {
                setIsAddUserModalOpen(false);
                showToast(`Created account for ${newUserForm.name} (${newUserForm.department}).`);
            },
            onError: (errors) => {
                setUserErrors(errors);
            },
            onFinish: () => setIsSavingUser(false),
        });
    };

    const openEditModal = (user) => {
        setEditingUser(user);
        setUserErrors({});
        setEditForm({ name: user.name, email: user.email, department: user.department, password: '' });
    };

    const handleUpdateUser = (e) => {
        e.preventDefault();
        setUserErrors({});
        setIsSavingUser(true);
        router.put(`/admin/users/${editingUser.id}`, editForm, {
            preserveScroll: true,
            onSuccess: () => {
                setEditingUser(null);
                showToast(`Successfully updated ${editForm.name}'s account.`);
            },
            onError: (errors) => {
                setUserErrors(errors);
            },
            onFinish: () => setIsSavingUser(false),
        });
    };

    const handleToggleUserActive = (user) => {
        const willDisable = user.is_active !== false;
        setConfirmState({
            title: willDisable ? 'Deactivate Staff Account' : 'Reactivate Staff Account',
            message: willDisable
                ? `Deactivate ${user.name}'s account? They will be blocked from signing in while preserving all historical clearance audit logs.`
                : `Reactivate ${user.name}'s account so they can sign in again?`,
            confirmLabel: willDisable ? 'Deactivate Account' : 'Reactivate Account',
            tone: willDisable ? 'warning' : 'teal',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post(`/admin/users/${user.id}/toggle-active`, {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(willDisable ? `Deactivated ${user.name}.` : `Reactivated ${user.name}.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || 'Failed to update account status.', true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const handleRevokeUserSession = (user) => {
        setConfirmState({
            title: 'Force Session Logout',
            message: `End all active login sessions for ${user.name}? They will have to sign in again on any shared workstation.`,
            confirmLabel: 'Force Logout',
            tone: 'warning',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.post(`/admin/users/${user.id}/revoke-session`, {}, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Ended active sessions for ${user.name}.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || 'Failed to revoke session.', true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const handleDeleteUser = (id, name) => {
        setConfirmState({
            title: 'Delete Staff Account',
            message: `Delete the account for ${name}?`,
            confirmLabel: 'Delete Account',
            tone: 'danger',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.delete(`/admin/users/${id}`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Account for ${name} has been deleted.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to delete account for ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    // --- DEPARTMENT HANDLERS ---
    const openDeptModal = (dept = null) => {
        setDeptErrors({});
        if (dept) {
            setEditingDept(dept);
            setDeptForm({
                name: dept.name,
                category: dept.category,
                ihomis_ward_codes: Array.isArray(dept.ihomis_ward_codes) ? dept.ihomis_ward_codes : [],
                is_24_7: dept.is_24_7 !== undefined ? Boolean(dept.is_24_7) : true,
                open_time: dept.open_time || '',
                close_time: dept.close_time || '',
            });
        } else {
            setEditingDept(null);
            setDeptForm({ name: '', category: 'Ward', ihomis_ward_codes: [], is_24_7: true, open_time: '', close_time: '' });
        }
        setIsDeptModalOpen(true);
    };

    const handleSaveDepartment = (e) => {
        e.preventDefault();
        setDeptErrors({});
        setIsSavingDept(true);
        if (editingDept) {
            router.put(`/admin/departments/${editingDept.id}`, deptForm, {
                preserveScroll: true,
                onSuccess: () => {
                    setIsDeptModalOpen(false);
                    showToast(`Updated department: ${deptForm.name}`);
                },
                onError: (errors) => {
                    setDeptErrors(errors);
                },
                onFinish: () => setIsSavingDept(false),
            });
        } else {
            router.post('/admin/departments', deptForm, {
                preserveScroll: true,
                onSuccess: () => {
                    setIsDeptModalOpen(false);
                    showToast(`Added new department: ${deptForm.name}`);
                },
                onError: (errors) => {
                    setDeptErrors(errors);
                },
                onFinish: () => setIsSavingDept(false),
            });
        }
    };

    const handleDeleteDepartment = (id, name) => {
        setConfirmState({
            title: 'Delete Department',
            message: `Delete ${name} from the system? This will remove it from all dropdowns.`,
            confirmLabel: 'Delete Department',
            tone: 'danger',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.delete(`/admin/departments/${id}`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`${name} has been removed.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to delete ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const openHolidayModal = () => {
        setHolidayErrors({});
        setHolidayForm({
            holiday_date: new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' }),
            name: '',
        });
        setIsHolidayModalOpen(true);
    };

    const handleSaveHoliday = (e) => {
        e.preventDefault();
        setHolidayErrors({});
        setIsSavingHoliday(true);
        router.post('/admin/holidays', holidayForm, {
            preserveScroll: true,
            onSuccess: () => {
                const savedYear = (holidayForm.holiday_date || '').slice(0, 4);
                if (savedYear && holidayYearFilter !== 'all' && holidayYearFilter !== savedYear) {
                    setHolidayYearFilter(savedYear);
                }
                setHolidayMonthFilter('all');
                if (holidayScopeFilter === 'national') {
                    setHolidayScopeFilter('all');
                }
                setIsHolidayModalOpen(false);
                showToast(`Added holiday: ${holidayForm.name} (${holidayForm.holiday_date}).`);
            },
            onError: (errors) => {
                setHolidayErrors(errors);
            },
            onFinish: () => setIsSavingHoliday(false),
        });
    };

    const handleDeleteHoliday = (id, name, dateStr) => {
        setConfirmState({
            title: 'Remove Holiday',
            message: `Remove ${name} (${dateStr}) from holidays? Credit and Collection will return to regular office hours on this date if it is a weekday.`,
            confirmLabel: 'Remove Holiday',
            tone: 'danger',
            onConfirm: () => {
                setIsConfirmRunning(true);
                router.delete(`/admin/holidays/${id}`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmState(null);
                        showToast(`Removed holiday: ${name}.`);
                    },
                    onError: (errors) => {
                        const msg = Object.values(errors || {}).flat().find(Boolean);
                        setConfirmState(null);
                        showToast(msg || `Failed to remove ${name}.`, true);
                    },
                    onFinish: () => setIsConfirmRunning(false),
                });
            },
        });
    };

    const availableWards = departments.filter(d => d.category === 'Ward').map(d => d.name);
    const wardOptions = availableWards.length > 0 ? availableWards : ['Emergency Room', 'Surgical Ward', 'Ortho Ward', 'OB Ward', 'Outpatient'];

    return (
        <PortalLayout>
            <Head title="ICT Admin Portal" />
            
            <div className="flex flex-col lg:flex-row gap-6 w-full max-w-[1600px] mx-auto p-4 sm:p-6 bg-slate-100 min-h-[calc(100vh-64px)] font-sans">

                {/* MOBILE / TABLET HORIZONTAL NAV BAR */}
                <div className="lg:hidden bg-slate-900 rounded-xl shadow-sm border border-slate-800 p-3.5 text-white space-y-2.5">
                    <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <div className="text-sm font-bold text-white truncate">ICT Admin Portal</div>
                            <div className="text-xs text-slate-300 truncate">System operations &amp; access</div>
                        </div>
                        {isDemoActive ? (
                            <div className="flex items-center gap-1.5 shrink-0">
                                <button
                                    type="button"
                                    disabled={isTogglingDemo}
                                    onClick={handleResetDemoMode}
                                    className="px-2.5 py-1.5 rounded-md text-xs font-bold bg-amber-400 hover:bg-amber-300 text-slate-950 transition-colors disabled:opacity-50"
                                >
                                    Reset Demo
                                </button>
                                <button
                                    type="button"
                                    disabled={isTogglingDemo}
                                    onClick={handleExitDemoMode}
                                    className="px-2.5 py-1.5 rounded-md text-xs font-bold bg-slate-800 hover:bg-slate-700 text-white border border-slate-600 transition-colors disabled:opacity-50"
                                >
                                    Exit Demo
                                </button>
                            </div>
                        ) : (
                            <button
                                type="button"
                                disabled={isTogglingDemo}
                                onClick={handleEnterDemoMode}
                                className="shrink-0 px-3 py-1.5 rounded-md text-xs font-bold bg-teal-500/20 hover:bg-teal-500/30 text-teal-200 border border-teal-400/30 transition-colors disabled:opacity-50"
                            >
                                {isTogglingDemo ? 'Starting...' : 'Demo Mode'}
                            </button>
                        )}
                    </div>

                    <nav className="flex items-center gap-1.5 overflow-x-auto pb-1" aria-label="Admin Portal sections">
                        {[
                            { key: 'analytics', label: 'Analytics' },
                            { key: 'patients', label: 'Routed Patients', badge: activeRoutingCount > 0 ? activeRoutingCount : null },
                            { key: 'discharge_slips', label: 'Discharge Slips' },
                            { key: 'staff', label: 'Staff Accounts', badge: activeUsersCount > 0 ? activeUsersCount : null },
                            { key: 'departments', label: 'Departments & Wards' },
                            { key: 'holidays', label: 'Holidays' },
                            { key: 'operations', label: 'System Health & Tools', badge: (systemHealth?.unmapped_ihomis_wards?.length ?? 0) > 0 ? systemHealth.unmapped_ihomis_wards.length : null },
                            { key: 'logs', label: 'Audit & Error Logs' },
                        ].map((item) => {
                            const active = activeTab === item.key;
                            return (
                                <button
                                    key={item.key}
                                    type="button"
                                    aria-current={active ? 'page' : undefined}
                                    onClick={() => setActiveTab(item.key)}
                                    className={`shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${
                                        active
                                            ? 'bg-teal-500/20 text-teal-300 border-teal-400/30'
                                            : 'text-slate-300 hover:text-white hover:bg-slate-800 border-slate-800'
                                    }`}
                                >
                                    <span>{item.label}</span>
                                    {item.badge !== null && item.badge !== undefined && (
                                        <span className="px-1.5 py-0.5 rounded-full bg-slate-800 text-slate-200 font-mono tabular-nums text-[11px]">
                                            {item.badge}
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                    </nav>
                </div>

                {/* DESKTOP LEFT SIDEBAR */}
                <aside className="hidden lg:flex bg-slate-900 rounded-xl shadow-sm border border-slate-800 p-4 flex-col shrink-0 w-64 self-start sticky top-6 text-white relative overflow-hidden">
                    <div className="absolute inset-0 bg-gradient-to-b from-slate-800 to-transparent opacity-50"></div>
                    <div className="relative z-10 mb-4 px-2 pt-1 border-b border-slate-700 pb-3.5">
                        <div className="text-lg font-extrabold text-white tracking-tight">ICT Admin Portal</div>
                        <p className="text-xs text-slate-300 mt-0.5">System operations &amp; access</p>
                    </div>

                    <nav className="relative z-10 space-y-1 flex-1" aria-label="Admin Portal sections">
                        <button
                            type="button"
                            aria-current={activeTab === 'analytics' ? 'page' : undefined}
                            onClick={() => setActiveTab('analytics')}
                            className={`w-full flex items-center space-x-2.5 px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'analytics' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                            <span>Analytics Overview</span>
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'patients' ? 'page' : undefined}
                            onClick={() => setActiveTab('patients')}
                            className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'patients' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <div className="flex items-center space-x-2.5">
                                <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                                <span>Routed Patients</span>
                            </div>
                            {activeRoutingCount > 0 && (
                                <span className="bg-amber-500/30 text-amber-300 text-[11px] px-2 py-0.5 rounded-full font-mono tabular-nums font-bold">
                                    {activeRoutingCount}
                                </span>
                            )}
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'discharge_slips' ? 'page' : undefined}
                            onClick={() => setActiveTab('discharge_slips')}
                            className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'discharge_slips' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <div className="flex items-center space-x-2.5">
                                <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                <span>Discharge Slips</span>
                            </div>
                            <span className="bg-teal-500/20 text-teal-300 border border-teal-500/30 text-[11px] px-1.5 py-0.5 rounded font-mono font-bold uppercase">
                                F01
                            </span>
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'staff' ? 'page' : undefined}
                            onClick={() => setActiveTab('staff')}
                            className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'staff' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <div className="flex items-center space-x-2.5">
                                <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                                <span>Staff Accounts</span>
                            </div>
                            {activeUsersCount > 0 && (
                                <span className="bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-[11px] px-2 py-0.5 rounded-full font-bold flex items-center space-x-1">
                                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" aria-hidden="true"></span>
                                    <span className="font-mono tabular-nums">{activeUsersCount}</span>
                                </span>
                            )}
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'departments' ? 'page' : undefined}
                            onClick={() => setActiveTab('departments')}
                            className={`w-full flex items-center space-x-2.5 px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'departments' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                            <span>Departments &amp; Wards</span>
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'holidays' ? 'page' : undefined}
                            onClick={() => setActiveTab('holidays')}
                            className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'holidays' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <div className="flex items-center space-x-2.5">
                                <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                <span>Holidays</span>
                            </div>
                            {holidays.length > 0 && (
                                <span className="bg-slate-700 text-slate-200 text-[11px] px-2 py-0.5 rounded-full font-mono tabular-nums font-bold">
                                    {holidays.length}
                                </span>
                            )}
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'operations' ? 'page' : undefined}
                            onClick={() => setActiveTab('operations')}
                            className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'operations' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <div className="flex items-center space-x-2.5">
                                <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                                <span>System Health &amp; Tools</span>
                            </div>
                            {(systemHealth?.unmapped_ihomis_wards?.length ?? 0) > 0 && (
                                <span className="bg-amber-500/30 text-amber-300 text-[11px] px-2 py-0.5 rounded-full font-mono tabular-nums font-bold">
                                    {systemHealth.unmapped_ihomis_wards.length}
                                </span>
                            )}
                        </button>

                        <button
                            type="button"
                            aria-current={activeTab === 'logs' ? 'page' : undefined}
                            onClick={() => setActiveTab('logs')}
                            className={`w-full flex items-center space-x-2.5 px-3.5 py-2.5 rounded-lg text-xs font-bold transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 ${activeTab === 'logs' ? 'bg-teal-500/20 text-teal-300 border-teal-400/30' : 'text-slate-300 hover:text-white hover:bg-slate-800 border-transparent'}`}
                        >
                            <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path></svg>
                            <span>Audit &amp; Error Logs</span>
                        </button>
                    </nav>

                    <div className={`relative z-10 mt-5 rounded-lg p-3.5 border ${isDemoActive ? 'bg-amber-500/15 border-amber-400/40' : 'bg-slate-800/80 border-slate-700/80'}`}>
                        <div className="flex items-center justify-between gap-2 mb-1.5">
                            <span className={`text-[11px] font-black uppercase tracking-wider ${isDemoActive ? 'text-amber-300' : 'text-slate-300'}`}>
                                {isDemoActive ? 'Demo Sandbox Active' : 'Demo Mode'}
                            </span>
                            {isDemoActive && (
                                <span className="w-2 h-2 rounded-full bg-amber-400" aria-hidden="true"></span>
                            )}
                        </div>
                        <p className="text-[11px] text-slate-300 leading-relaxed mb-3">
                            {isDemoActive
                                ? 'All edits stay inside your isolated sample database.'
                                : 'Switch to isolated sample data for training or testing.'}
                        </p>
                        {isDemoActive ? (
                            <div className="space-y-1.5">
                                <Link
                                    href="/admin/demo/route-patient"
                                    className="block w-full text-center px-3 py-1.5 rounded-md text-xs font-bold bg-teal-500/20 hover:bg-teal-500/30 text-teal-200 border border-teal-400/30 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400"
                                >
                                    Route Patient (Demo)
                                </Link>
                                <Link
                                    href="/qmo?tab=variances"
                                    className="block w-full text-center px-3 py-1.5 rounded-md text-xs font-bold bg-teal-500/20 hover:bg-teal-500/30 text-teal-200 border border-teal-400/30 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400"
                                >
                                    Log CAPA Variance (Demo)
                                </Link>
                                <button
                                    type="button"
                                    onClick={() => setActiveTab('operations')}
                                    className={`w-full px-3 py-1.5 rounded-md text-xs font-bold border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-300 ${
                                        isDemoMaintenanceActive
                                            ? 'bg-rose-500/25 hover:bg-rose-500/35 text-rose-200 border-rose-400/50'
                                            : 'bg-slate-800/90 hover:bg-slate-700 text-amber-200 border-amber-400/30'
                                    }`}
                                >
                                    {isDemoMaintenanceActive ? 'Maintenance Mode: ON' : 'Maintenance Mode (Demo)'}
                                </button>
                                <button
                                    type="button"
                                    disabled={isTogglingDemo}
                                    onClick={handleResetDemoMode}
                                    className="w-full px-3 py-1.5 rounded-md text-xs font-bold bg-amber-400 hover:bg-amber-300 text-slate-950 transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-300"
                                >
                                    Reset Demo Data
                                </button>
                                <button
                                    type="button"
                                    disabled={isTogglingDemo}
                                    onClick={handleExitDemoMode}
                                    className="w-full px-3 py-1.5 rounded-md text-xs font-bold bg-slate-800 hover:bg-slate-700 text-white border border-slate-600 transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400"
                                >
                                    Exit Demo Mode
                                </button>
                            </div>
                        ) : (
                            <button
                                type="button"
                                disabled={isTogglingDemo}
                                onClick={handleEnterDemoMode}
                                className="w-full px-3 py-2 rounded-md text-xs font-bold bg-teal-500/20 hover:bg-teal-500/30 text-teal-200 border border-teal-400/30 transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-400"
                            >
                                {isTogglingDemo ? 'Starting Demo...' : 'Enter Demo Mode'}
                            </button>
                        )}
                    </div>
                </aside>

                {/* MAIN CONTENT */}
                {activeTab === 'operations' ? (
                    <div className="flex-1 min-w-0">
                        <IctOperationsPanel
                            key={demoRenderKey}
                            initialHealth={systemHealth}
                            initialAnnouncement={announcement}
                            departments={departments}
                            onOpenDepartments={() => setActiveTab('departments')}
                            onToast={showToast}
                        />
                    </div>
                ) : activeTab === 'logs' ? (
                    <div className="flex-1 min-w-0">
                        <IctLogsPanel key={demoRenderKey} />
                    </div>
                ) : (
                <div className="flex-1 min-w-0 bg-white rounded-xl shadow-sm border border-slate-200 flex flex-col overflow-hidden">
                    {activeTab === 'discharge_slips' ? (
                        <DischargeSlipPanel key={demoRenderKey} initialSubView="masterlist" mode="admin" canDelete={true} />
                    ) : (
                    <>
                    <div className="px-6 py-5 border-b border-slate-200 bg-slate-50 flex flex-col md:flex-row justify-between items-start md:items-center gap-4 shrink-0">
                        <div>
                            <h1 id="admin-section-heading" className="text-xl font-bold text-slate-900 tracking-tight">
                                {activeTab === 'analytics' && 'Hospital Performance'}
                                {activeTab === 'patients' && 'Clearance Routing Management'}
                                {activeTab === 'staff' && 'Staff Accounts & Active Users'}
                                {activeTab === 'departments' && 'Hospital Departments'}
                                {activeTab === 'holidays' && 'Holidays & Local Non-Working Days'}
                            </h1>
                            <p className="text-xs text-slate-600 font-medium mt-0.5">
                                {activeTab === 'analytics' && 'Monitor live department clearance speeds.'}
                                {activeTab === 'patients' && 'View, cancel, or re-activate patient clearance transactions.'}
                                {activeTab === 'staff' && `Monitor real-time online staff and manage permissions (${activeUsersCount} currently online).`}
                                {activeTab === 'departments' && 'Manage available wards and cost centers.'}
                                {activeTab === 'holidays' && 'Configure national or local holidays to unlock Billing off-hours Credit & Collection clearance.'}
                            </p>
                        </div>
                        
                        <div className="flex flex-wrap items-center gap-3 w-full md:w-auto">
                            {activeTab !== 'analytics' && (
                                <div className="w-full md:w-72 relative">
                                    <svg className="w-4 h-4 absolute left-3 top-2.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                    <input 
                                        ref={searchInputRef}
                                        type="text" 
                                        value={activeSearchTerm}
                                        onChange={e => updateActiveSearchTerm(e.target.value)}
                                        aria-label={`Search ${activeTab}`}
                                        className="w-full pl-9 pr-8 py-2 rounded-lg border-slate-300 shadow-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500 text-sm transition-colors duration-150" 
                                        placeholder={`Search ${activeTab === 'patients' ? 'patients, hospital #, ward...' : activeTab === 'staff' ? 'staff, email, department, IP...' : activeTab}...`}
                                    />
                                    {activeSearchTerm ? (
                                        <button
                                            type="button"
                                            aria-label="Clear search"
                                            onClick={() => updateActiveSearchTerm('')}
                                            className="absolute right-2.5 top-2.5 text-slate-600 hover:text-slate-900 p-0.5 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                        >
                                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                                        </button>
                                    ) : (
                                        <kbd className="hidden sm:inline-block absolute right-2.5 top-2 px-1.5 py-0.5 text-[11px] font-mono font-semibold text-slate-600 bg-slate-100 border border-slate-200 rounded">
                                            /
                                        </kbd>
                                    )}
                                </div>
                            )}
                            {activeTab === 'staff' && (
                                <button type="button" onClick={() => openAddUserModal()} className="bg-teal-600 hover:bg-teal-700 text-white px-4 py-2 rounded-lg text-sm font-bold shadow-sm transition-colors whitespace-nowrap flex items-center space-x-1">
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4v16m8-8H4"></path></svg>
                                    <span>Add User / Admin</span>
                                </button>
                            )}
                            {activeTab === 'departments' && (
                                <button type="button" onClick={() => openDeptModal()} className="bg-teal-600 hover:bg-teal-700 text-white px-4 py-2 rounded-lg text-sm font-bold shadow-sm transition-colors whitespace-nowrap flex items-center space-x-1">
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4v16m8-8H4"></path></svg>
                                    <span>Add New</span>
                                </button>
                            )}
                            {activeTab === 'holidays' && (
                                <button type="button" onClick={openHolidayModal} className="bg-teal-600 hover:bg-teal-700 text-white px-4 py-2 rounded-lg text-sm font-bold shadow-sm transition-colors whitespace-nowrap flex items-center space-x-1">
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4v16m8-8H4"></path></svg>
                                    <span>Add Holiday</span>
                                </button>
                            )}
                        </div>
                    </div>

                    {activeTab === 'patients' && (
                        <div className="px-6 py-3 bg-white border-b border-slate-200 flex flex-wrap items-center justify-between gap-3 shrink-0">
                            <div className="flex flex-wrap items-center gap-2.5">
                                <div
                                    className="inline-flex flex-wrap items-center gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200 text-xs font-bold"
                                    role="group"
                                    aria-label="Filter routed patients by status"
                                >
                                    {[
                                        { id: 'all', label: 'All' },
                                        { id: 'Routing in Progress', label: 'In Progress' },
                                        { id: 'Cleared', label: 'Cleared' },
                                        { id: 'Cancelled', label: 'Cancelled' },
                                        { id: 'Archived', label: 'Archived' },
                                    ].map((pill) => (
                                        <button
                                            key={pill.id}
                                            type="button"
                                            aria-pressed={patientFilter === pill.id}
                                            onClick={() => setPatientFilter(pill.id)}
                                            className={`px-2.5 py-1 rounded-md transition-colors ${patientFilter === pill.id ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                        >
                                            {pill.label}
                                        </button>
                                    ))}
                                </div>

                                <select
                                    aria-label="Filter routed patients by originating ward"
                                    value={patientWardFilter}
                                    onChange={(e) => setPatientWardFilter(e.target.value)}
                                    className="py-1.5 pl-3 pr-7 bg-slate-50 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                >
                                    <option value="all">All Wards</option>
                                    {patientWardOptions.map((ward) => (
                                        <option key={ward} value={ward}>{ward}</option>
                                    ))}
                                </select>

                                <select
                                    aria-label="Filter routed patients by clinical flag"
                                    value={patientFlagFilter}
                                    onChange={(e) => setPatientFlagFilter(e.target.value)}
                                    className="py-1.5 pl-3 pr-7 bg-slate-50 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                >
                                    <option value="all">All Flags</option>
                                    <option value="oecb">OECB</option>
                                    <option value="oxygen">Oxygen</option>
                                    <option value="or">+ OR</option>
                                    <option value="nicu">Baby / NICU</option>
                                    <option value="hdu">+ HDU</option>
                                </select>
                            </div>

                            <div className="flex items-center gap-3 text-xs">
                                {hasActivePatientFilters && (
                                    <button
                                        type="button"
                                        onClick={resetPatientFilters}
                                        className="font-bold text-teal-700 hover:text-teal-900 underline"
                                    >
                                        Reset filters
                                    </button>
                                )}
                                <span className="font-semibold text-slate-500 tabular-nums">
                                    Showing <strong className="text-slate-800">{filteredTransactions.length}</strong> of {transactions.length}
                                </span>
                            </div>
                        </div>
                    )}

                    {activeTab === 'staff' && (
                        <div className="px-6 py-3 bg-white border-b border-slate-200 flex flex-wrap items-center justify-between gap-3 shrink-0">
                            <div className="flex flex-wrap items-center gap-2.5">
                                <div
                                    className="inline-flex flex-wrap items-center gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200 text-xs font-bold"
                                    role="group"
                                    aria-label="Filter staff accounts by status"
                                >
                                    <button
                                        type="button"
                                        aria-pressed={staffFilter === 'all'}
                                        onClick={() => setStaffFilter('all')}
                                        className={`px-2.5 py-1 rounded-md tabular-nums transition-colors ${staffFilter === 'all' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                    >
                                        All ({staff.length})
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={staffFilter === 'online'}
                                        onClick={() => setStaffFilter('online')}
                                        className={`px-2.5 py-1 rounded-md tabular-nums transition-colors inline-flex items-center gap-1.5 ${staffFilter === 'online' ? 'bg-white text-emerald-800 shadow-sm' : 'text-emerald-700 hover:text-emerald-900'}`}
                                    >
                                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>
                                        <span>Online ({activeUsersCount})</span>
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={staffFilter === 'offline'}
                                        onClick={() => setStaffFilter('offline')}
                                        className={`px-2.5 py-1 rounded-md tabular-nums transition-colors ${staffFilter === 'offline' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                    >
                                        Offline ({staff.length - activeUsersCount})
                                    </button>
                                </div>

                                <select
                                    aria-label="Filter staff accounts by assigned department"
                                    value={staffDeptFilter}
                                    onChange={(e) => setStaffDeptFilter(e.target.value)}
                                    className="py-1.5 pl-3 pr-7 bg-slate-50 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                >
                                    <option value="all">All Departments</option>
                                    {staffDeptOptions.map((dept) => (
                                        <option key={dept} value={dept}>{dept}</option>
                                    ))}
                                </select>
                            </div>

                            <div className="flex items-center gap-3 text-xs">
                                {hasActiveStaffFilters && (
                                    <button
                                        type="button"
                                        onClick={resetStaffFilters}
                                        className="font-bold text-teal-700 hover:text-teal-900 underline"
                                    >
                                        Reset filters
                                    </button>
                                )}
                                <span className="font-semibold text-slate-500 tabular-nums">
                                    Showing <strong className="text-slate-800">{filteredStaff.length}</strong> of {staff.length}
                                </span>
                            </div>
                        </div>
                    )}

                    {activeTab === 'departments' && (
                        <div className="px-6 py-3 bg-white border-b border-slate-200 flex flex-wrap items-center justify-between gap-3 shrink-0">
                            <div
                                className="inline-flex flex-wrap items-center gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200 text-xs font-bold"
                                role="group"
                                aria-label="Filter departments by category"
                            >
                                <button
                                    type="button"
                                    aria-pressed={deptCategoryFilter === 'all'}
                                    onClick={() => setDeptCategoryFilter('all')}
                                    className={`px-2.5 py-1 rounded-md tabular-nums transition-colors ${deptCategoryFilter === 'all' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                >
                                    All Categories ({departments.length})
                                </button>
                                {deptCategoryOptions.map((cat) => (
                                    <button
                                        key={cat}
                                        type="button"
                                        aria-pressed={deptCategoryFilter === cat}
                                        onClick={() => setDeptCategoryFilter(cat)}
                                        className={`px-2.5 py-1 rounded-md tabular-nums transition-colors ${deptCategoryFilter === cat ? 'bg-white text-teal-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                    >
                                        {cat} ({departments.filter((d) => d.category === cat).length})
                                    </button>
                                ))}
                            </div>

                            <div className="flex items-center gap-3 text-xs">
                                {hasActiveDeptFilters && (
                                    <button
                                        type="button"
                                        onClick={resetDeptFilters}
                                        className="font-bold text-teal-700 hover:text-teal-900 underline"
                                    >
                                        Reset filters
                                    </button>
                                )}
                                <span className="font-semibold text-slate-500 tabular-nums">
                                    Showing <strong className="text-slate-800">{filteredDepts.length}</strong> of {departments.length}
                                </span>
                            </div>
                        </div>
                    )}

                    {activeTab === 'holidays' && (
                        <div className="px-6 py-3 bg-white border-b border-slate-200 flex flex-wrap items-center justify-between gap-3 shrink-0">
                            <div className="flex flex-wrap items-center gap-2.5">
                                {holidayYears.length > 0 && (
                                    <div
                                        className="inline-flex flex-wrap items-center gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200 text-xs font-bold"
                                        role="group"
                                        aria-label="Filter holidays by year"
                                    >
                                        <button
                                            type="button"
                                            aria-pressed={holidayYearFilter === 'all'}
                                            onClick={() => setHolidayYearFilter('all')}
                                            className={`px-2.5 py-1 rounded-md transition-colors ${holidayYearFilter === 'all' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                        >
                                            All Years
                                        </button>
                                        {holidayYears.map((yr) => (
                                            <button
                                                key={yr}
                                                type="button"
                                                aria-pressed={holidayYearFilter === yr}
                                                onClick={() => setHolidayYearFilter(yr)}
                                                className={`px-2.5 py-1 rounded-md tabular-nums transition-colors ${holidayYearFilter === yr ? 'bg-white text-teal-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                            >
                                                {yr}
                                            </button>
                                        ))}
                                    </div>
                                )}

                                <div
                                    className="inline-flex flex-wrap items-center gap-1 bg-slate-100 p-1 rounded-lg border border-slate-200 text-xs font-bold"
                                    role="group"
                                    aria-label="Filter holidays by type"
                                >
                                    {[
                                        { id: 'all', label: 'All Types' },
                                        { id: 'upcoming', label: 'Upcoming' },
                                        { id: 'national', label: 'National' },
                                        { id: 'local', label: 'Local / Custom' },
                                    ].map((opt) => (
                                        <button
                                            key={opt.id}
                                            type="button"
                                            aria-pressed={holidayScopeFilter === opt.id}
                                            onClick={() => setHolidayScopeFilter(opt.id)}
                                            className={`px-2.5 py-1 rounded-md transition-colors ${holidayScopeFilter === opt.id ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`}
                                        >
                                            {opt.label}
                                        </button>
                                    ))}
                                </div>

                                <select
                                    aria-label="Filter holidays by month"
                                    value={holidayMonthFilter}
                                    onChange={(e) => setHolidayMonthFilter(e.target.value)}
                                    className="py-1.5 pl-3 pr-7 bg-slate-50 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                >
                                    <option value="all">All Months</option>
                                    {MONTH_OPTIONS.map((m) => (
                                        <option key={m.value} value={m.value}>{m.label}</option>
                                    ))}
                                </select>
                            </div>

                            <div className="flex items-center gap-3 text-xs">
                                {hasActiveHolidayFilters && (
                                    <button
                                        type="button"
                                        onClick={resetHolidayFilters}
                                        className="font-bold text-teal-700 hover:text-teal-900 underline"
                                    >
                                        Reset filters
                                    </button>
                                )}
                                <span className="font-semibold text-slate-500 tabular-nums">
                                    Showing <strong className="text-slate-800">{filteredHolidays.length}</strong> of {holidays.length}
                                </span>
                            </div>
                        </div>
                    )}

                    <div className={`overflow-y-auto flex-1 ${activeTab === 'analytics' ? 'bg-slate-50/50' : 'bg-white'}`}>
                        {activeTab === 'analytics' ? (
                            <div className="p-6 md:p-8">
                                <div className="max-w-3xl mx-auto">
                                    <TurnaroundChart key={demoRenderKey} />
                                </div>
                            </div>
                        ) : (
                            <table aria-labelledby="admin-section-heading" className="w-full text-left border-collapse">
                                <thead className="sticky top-0 bg-white shadow-sm z-10">
                                    {activeTab === 'patients' ? (
                                        <tr className="text-slate-600 text-[11px] font-bold uppercase tracking-wider border-b border-slate-200 bg-slate-50">
                                            <th scope="col" className="p-3.5 pl-6">Patient &amp; Encounter</th>
                                            <th scope="col" className="p-3.5">Originating Ward</th>
                                            <th scope="col" className="p-3.5">Status &amp; Cleared Stations</th>
                                            <th scope="col" className="p-3.5 text-right pr-6">Routing Actions</th>
                                        </tr>
                                    ) : activeTab === 'staff' ? (
                                        <tr className="text-slate-600 text-[11px] font-bold uppercase tracking-wider border-b border-slate-200 bg-slate-50">
                                            <th scope="col" className="p-3.5 pl-6">Staff Member &amp; Account</th>
                                            <th scope="col" className="p-3.5">Assigned Department</th>
                                            <th scope="col" className="p-3.5">Live Status &amp; Activity</th>
                                            <th scope="col" className="p-3.5 text-right pr-6">Actions</th>
                                        </tr>
                                    ) : activeTab === 'holidays' ? (
                                        <tr className="text-slate-600 text-[11px] font-bold uppercase tracking-wider border-b border-slate-200 bg-slate-50">
                                            <th scope="col" className="p-3.5 pl-6">Date</th>
                                            <th scope="col" className="p-3.5">Holiday / Occasion</th>
                                            <th scope="col" className="p-3.5">Classification</th>
                                            <th scope="col" className="p-3.5 text-right pr-6">Action</th>
                                        </tr>
                                    ) : (
                                        <tr className="text-slate-600 text-[11px] font-bold uppercase tracking-wider border-b border-slate-200 bg-slate-50">
                                            <th scope="col" className="p-3.5 pl-6">Department Name</th>
                                            <th scope="col" className="p-3.5">Category &amp; Hours</th>
                                            <th scope="col" className="p-3.5">iHOMIS Ward (hward)</th>
                                            <th scope="col" className="p-3.5 text-right pr-6">Actions</th>
                                        </tr>
                                    )}
                                </thead>
                                <tbody className="text-sm divide-y divide-slate-100">
                                    {activeTab === 'patients' ? (
                                        filteredTransactions.length === 0 ? (
                                            <tr>
                                                <td colSpan="4" className="p-10 text-center">
                                                    <p className="text-sm font-bold text-slate-700">
                                                        {transactions.length === 0
                                                            ? 'No routed patient records found.'
                                                            : 'No routed patients match your current filters.'}
                                                    </p>
                                                    <p className="text-xs text-slate-500 mt-1">
                                                        {transactions.length === 0
                                                            ? 'Try searching by patient name or hospital number to load older records.'
                                                            : 'Try clearing the status, ward, flag, or search filters.'}
                                                    </p>
                                                    {transactions.length > 0 && hasActivePatientFilters && (
                                                        <button
                                                            type="button"
                                                            onClick={resetPatientFilters}
                                                            className="mt-3 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors"
                                                        >
                                                            Reset Filters
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ) : (
                                            filteredTransactions.map((tx) => (
                                                <tr key={tx.id} className="hover:bg-slate-50 transition-colors">
                                                    <td className="p-3.5 pl-6">
                                                        <div className="font-bold text-slate-800 text-sm leading-snug">{tx.patient_name}</div>
                                                        <div className="flex flex-wrap items-center gap-2 mt-1 text-xs">
                                                            <span className="font-mono text-slate-600 bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200 tabular-nums">
                                                                Hosp #: {tx.hospital_number}
                                                            </span>
                                                            <span className="font-mono text-slate-500 text-[11px] tabular-nums">
                                                                Enc: {tx.enccode}
                                                            </span>
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-2 mt-1.5">
                                                            <span className="text-[11px] text-slate-500 tabular-nums">
                                                                Routed: {new Date(tx.created_at).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' })} {new Date(tx.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
                                                            </span>
                                                            {tx.is_oecb ? (
                                                                <span className="bg-amber-100 text-amber-800 text-[11px] font-black px-1.5 py-0.5 rounded border border-amber-300">
                                                                    OECB
                                                                </span>
                                                            ) : null}
                                                            {tx.has_oxygen ? (
                                                                <span className="bg-sky-100 text-sky-800 text-[11px] font-bold px-1.5 py-0.5 rounded border border-sky-300" title={tx.oxygen_remarks}>
                                                                    Oxygen
                                                                </span>
                                                            ) : null}
                                                            {tx.requires_or ? (
                                                                <span className="bg-teal-100 text-teal-800 text-[11px] font-bold px-1.5 py-0.5 rounded border border-teal-300">
                                                                    + OR
                                                                </span>
                                                            ) : null}
                                                            {tx.requires_nicu ? (
                                                                <span className="bg-sky-100 text-sky-800 text-[11px] font-bold px-1.5 py-0.5 rounded border border-sky-300">
                                                                    Baby / NICU
                                                                </span>
                                                            ) : null}
                                                            {tx.requires_hdu ? (
                                                                <span className="bg-slate-100 text-slate-800 text-[11px] font-bold px-1.5 py-0.5 rounded border border-slate-400">
                                                                    + HDU
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                    <td className="p-3.5">
                                                        <span className="font-bold text-slate-700 text-sm block">{tx.room_ward || 'Unknown Ward'}</span>
                                                        {tx.encoded_by && (
                                                            <span className="text-xs text-slate-500 block mt-0.5">By: {tx.encoded_by}</span>
                                                        )}
                                                    </td>
                                                    <td className="p-3.5">
                                                        <div className="mb-2">
                                                            <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold border ${
                                                                tx.overall_status === 'Cleared'
                                                                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                                                    : (tx.overall_status === 'Cancelled'
                                                                        ? 'bg-rose-50 text-rose-700 border-rose-200'
                                                                        : (tx.overall_status === 'Archived'
                                                                            ? 'bg-slate-100 text-slate-600 border-slate-300'
                                                                            : 'bg-amber-50 text-amber-700 border-amber-200'))
                                                            }`}>
                                                                <span aria-hidden="true" className={`w-1.5 h-1.5 rounded-full mr-1.5 ${
                                                                    tx.overall_status === 'Cleared'
                                                                        ? 'bg-emerald-500'
                                                                        : (tx.overall_status === 'Cancelled'
                                                                            ? 'bg-rose-500'
                                                                            : (tx.overall_status === 'Archived'
                                                                                ? 'bg-slate-400'
                                                                                : 'bg-amber-500'))
                                                                }`}></span>
                                                                {tx.overall_status}
                                                            </span>
                                                        </div>
                                                        <div className="flex flex-wrap gap-1 max-w-xs">
                                                            {tx.cleared_departments && tx.cleared_departments.length > 0 ? (
                                                                tx.cleared_departments.map((dept, i) => (
                                                                    <span key={i} className="bg-slate-100 text-slate-700 text-[11px] font-semibold px-1.5 py-0.5 rounded border border-slate-200">
                                                                        {dept}
                                                                    </span>
                                                                ))
                                                            ) : (
                                                                <span className="text-xs text-slate-500 italic">No stations cleared yet</span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="p-3.5 pr-6 text-right">
                                                        <div className="flex items-center justify-end gap-2 flex-wrap">
                                                            <button
                                                                type="button"
                                                                onClick={() => openEditPatientModal(tx)}
                                                                aria-label={`Edit routing details for ${tx.patient_name}`}
                                                                className="bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-300 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm flex items-center space-x-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                                title="Edit patient routing details"
                                                            >
                                                                <svg className="w-3.5 h-3.5 text-amber-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                                                <span>Edit</span>
                                                            </button>
                                                            {tx.overall_status !== 'Cancelled' && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handlePrintF07(tx.enccode)}
                                                                    disabled={preparingPrintEnccode === tx.enccode}
                                                                    className="bg-teal-50 hover:bg-teal-100 text-teal-800 border border-teal-300 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm inline-flex items-center space-x-1 disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                                    title="Print F07 clearance slip"
                                                                    aria-label={`Print F07 for ${tx.patient_name}`}
                                                                >
                                                                    {preparingPrintEnccode === tx.enccode ? (
                                                                        <>
                                                                            <svg className="w-3.5 h-3.5 text-teal-700 animate-spin motion-reduce:animate-none" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                                                                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                                                                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                                                            </svg>
                                                                            <span>Printing...</span>
                                                                        </>
                                                                    ) : (
                                                                        <>
                                                                            <svg className="w-3.5 h-3.5 text-teal-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                                                            <span>F07</span>
                                                                        </>
                                                                    )}
                                                                </button>
                                                            )}
                                                            {tx.overall_status !== 'Cancelled' && Array.isArray(tx.cleared_departments) && tx.cleared_departments.length > 0 && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => openUndoClearanceModal(tx)}
                                                                    aria-label={`Undo clearance for ${tx.patient_name}`}
                                                                    className="bg-orange-50 hover:bg-orange-100 text-orange-800 border border-orange-300 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm flex items-center space-x-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-orange-600"
                                                                    title="Undo clearance for selected stations"
                                                                >
                                                                    <svg className="w-3.5 h-3.5 text-orange-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 10h10a5 5 0 015 5v2M3 10l4-4m-4 4l4 4"></path></svg>
                                                                    <span>Undo Clearance</span>
                                                                </button>
                                                            )}
                                                            {tx.overall_status === 'Routing in Progress' && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleClearAllCostCenters(tx.id, tx.patient_name)}
                                                                        aria-label={`Clear all cost centers for ${tx.patient_name}`}
                                                                        className="bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-300 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm flex items-center space-x-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                                                                        title="Automatically clear all required cost centers for this patient"
                                                                    >
                                                                        <svg className="w-3.5 h-3.5 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7"></path></svg>
                                                                        <span>Clear All</span>
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleCancelPatient(tx.id, tx.patient_name)}
                                                                        aria-label={`Cancel clearance routing for ${tx.patient_name}`}
                                                                        className="bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm flex items-center space-x-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                                                                        title="Cancel clearance routing for this patient"
                                                                    >
                                                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                                                                        <span>Cancel Routing</span>
                                                                    </button>
                                                                </>
                                                            )}
                                                            {tx.overall_status === 'Cancelled' && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleReactivatePatient(tx.id, tx.patient_name)}
                                                                    aria-label={`Re-activate clearance routing for ${tx.patient_name}`}
                                                                    className="bg-teal-50 hover:bg-teal-100 text-teal-800 border border-teal-300 px-3 py-1.5 min-h-[32px] rounded-lg text-xs font-bold transition-colors duration-150 shadow-sm flex items-center space-x-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                                    title="Re-activate clearance routing"
                                                                >
                                                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                                                                    <span>Re-activate</span>
                                                                </button>
                                                            )}
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDeletePatient(tx.id, tx.patient_name)}
                                                                className="text-slate-600 hover:text-rose-700 p-1.5 min-h-[32px] min-w-[32px] inline-flex items-center justify-center rounded hover:bg-slate-100 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                                                                title="Permanently delete record"
                                                                aria-label={`Permanently delete ${tx.patient_name}`}
                                                            >
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))
                                        )
                                    ) : activeTab === 'staff' ? (
                                        filteredStaff.length === 0 ? (
                                            <tr>
                                                <td colSpan="4" className="p-10 text-center">
                                                    <p className="text-sm font-bold text-slate-700">
                                                        {staff.length === 0
                                                            ? 'No staff accounts configured yet.'
                                                            : 'No staff accounts match your current filters.'}
                                                    </p>
                                                    <p className="text-xs text-slate-500 mt-1">
                                                        {staff.length === 0
                                                            ? 'Click "Add User / Admin" to create the first staff account.'
                                                            : 'Try clearing the status, department, or search filters.'}
                                                    </p>
                                                    {staff.length > 0 && hasActiveStaffFilters && (
                                                        <button
                                                            type="button"
                                                            onClick={resetStaffFilters}
                                                            className="mt-3 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors"
                                                        >
                                                            Reset Filters
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ) : (
                                            filteredStaff.map((user) => (
                                                <tr key={user.id} className="hover:bg-slate-50 transition-colors">
                                                    <td className="p-3.5 pl-6">
                                                        <div className="flex items-center space-x-3">
                                                            <div className="relative shrink-0">
                                                                <div className={`w-9 h-9 rounded-full flex items-center justify-center font-bold text-xs ${
                                                                    user.is_online 
                                                                        ? 'bg-emerald-100 text-emerald-800 border-2 border-emerald-300' 
                                                                        : 'bg-slate-100 text-slate-600 border border-slate-200'
                                                                }`}>
                                                                    {(user.name || 'U').split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase()}
                                                                </div>
                                                                <span className={`absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full border-2 border-white ${
                                                                    user.is_online ? 'bg-emerald-500' : 'bg-slate-300'
                                                                }`} title={user.is_online ? 'Online now' : 'Offline'}></span>
                                                            </div>
                                                            <div>
                                                                <div className="font-bold text-slate-800 flex items-center space-x-2">
                                                                    <span>{user.name}</span>
                                                                    {user.department === 'ICT / Admin' && (
                                                                        <span className="bg-teal-100 text-teal-800 border border-teal-200 text-[11px] font-bold px-1.5 py-0.5 rounded">ADMIN</span>
                                                                    )}
                                                                    {user.is_active === false && (
                                                                        <span className="bg-rose-100 text-rose-800 border border-rose-200 text-[11px] font-bold px-1.5 py-0.5 rounded">DISABLED</span>
                                                                    )}
                                                                </div>
                                                                <div className="text-xs text-slate-500 font-medium">{user.email}</div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="p-3.5">
                                                        <span className="bg-slate-100 text-slate-700 text-xs font-bold px-2.5 py-1 rounded border border-slate-200">{user.department}</span>
                                                    </td>
                                                    <td className="p-3.5">
                                                        {user.is_online ? (
                                                            <div>
                                                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1.5" aria-hidden="true"></span>
                                                                    Active Now
                                                                </span>
                                                                <div className="text-[11px] text-slate-500 mt-1 flex items-center space-x-2">
                                                                    <span>{user.last_seen_human}</span>
                                                                    {user.last_ip_address && (
                                                                        <span className="font-mono tabular-nums text-[11px] bg-slate-100 px-1.5 py-0.5 rounded text-slate-700 border border-slate-200">
                                                                            IP: {user.last_ip_address}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        ) : (
                                                            <div>
                                                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-600 border border-slate-200">
                                                                    <span className="w-1.5 h-1.5 rounded-full bg-slate-400 mr-1.5" aria-hidden="true"></span>
                                                                    Offline
                                                                </span>
                                                                <div className="text-[11px] text-slate-500 mt-1">
                                                                    {user.last_seen_at ? `Last active ${user.last_seen_human}` : 'Never logged in'}
                                                                </div>
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="p-3.5 pr-6 text-right align-middle whitespace-nowrap">
                                                        <div className="inline-flex items-center justify-end gap-2 flex-wrap">
                                                            {user.is_online && user.id !== auth?.user?.id && (
                                                                <button
                                                                    type="button"
                                                                    aria-label={`Chat with ${user.name}`}
                                                                    onClick={() =>
                                                                        window.dispatchEvent(
                                                                            new CustomEvent('rmph:open-chat', {
                                                                                detail: {
                                                                                    id: user.id,
                                                                                    name: user.name,
                                                                                    department: user.department,
                                                                                    is_online: user.is_online,
                                                                                    last_seen_human: user.last_seen_human,
                                                                                },
                                                                            }),
                                                                        )
                                                                    }
                                                                    className="px-3 py-1.5 min-h-[32px] rounded-md border border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100 font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                                                                >
                                                                    Chat
                                                                </button>
                                                            )}
                                                            <button
                                                                type="button"
                                                                aria-label={`Edit staff account ${user.name}`}
                                                                onClick={() => openEditModal(user)}
                                                                className="px-3 py-1.5 min-h-[32px] rounded-md border border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100 font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                            >
                                                                Edit
                                                            </button>
                                                            {user.id !== auth?.user?.id && user.department !== 'ICT / Admin' && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        aria-label={`${user.is_active === false ? 'Enable' : 'Disable'} account for ${user.name}`}
                                                                        onClick={() => handleToggleUserActive(user)}
                                                                        className={`px-3 py-1.5 min-h-[32px] rounded-md border font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                                                                            user.is_active === false
                                                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100'
                                                                                : 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100'
                                                                        }`}
                                                                    >
                                                                        {user.is_active === false ? 'Enable' : 'Disable'}
                                                                    </button>
                                                                    {user.is_online && (
                                                                        <button
                                                                            type="button"
                                                                            aria-label={`Force logout ${user.name}`}
                                                                            onClick={() => handleRevokeUserSession(user)}
                                                                            className="px-3 py-1.5 min-h-[32px] rounded-md border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                                        >
                                                                            Force Logout
                                                                        </button>
                                                                    )}
                                                                </>
                                                            )}
                                                            <button
                                                                type="button"
                                                                aria-label={`Delete staff account ${user.name}`}
                                                                onClick={() => handleDeleteUser(user.id, user.name)}
                                                                className="px-3 py-1.5 min-h-[32px] rounded-md border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 font-bold text-[11px] transition-colors disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                                                                disabled={user.department === 'ICT / Admin'}
                                                            >
                                                                Delete
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))
                                        )
                                    ) : activeTab === 'holidays' ? (
                                        filteredHolidays.length === 0 ? (
                                            <tr>
                                                <td colSpan="4" className="p-10 text-center">
                                                    <p className="text-sm font-bold text-slate-700">
                                                        {holidays.length === 0
                                                            ? 'No holidays configured yet.'
                                                            : 'No holidays match your current filters.'}
                                                    </p>
                                                    <p className="text-xs text-slate-500 mt-1">
                                                        {holidays.length === 0
                                                            ? 'Click "Add Holiday" to configure a national or local holiday.'
                                                            : 'Try clearing the year, type, month, or search filters.'}
                                                    </p>
                                                    {holidays.length > 0 && hasActiveHolidayFilters && (
                                                        <button
                                                            type="button"
                                                            onClick={resetHolidayFilters}
                                                            className="mt-3 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors"
                                                        >
                                                            Reset Filters
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ) : (
                                            filteredHolidays.map((h) => {
                                                const isToday = h.holiday_date === todayLocal;
                                                const isPast = (h.holiday_date || '') < todayLocal;
                                                const isNational = isNationalHoliday(h);
                                                const { dateLabel, weekday } = formatHolidayDisplay(h.holiday_date);
                                                return (
                                                    <tr
                                                        key={h.id}
                                                        className={`hover:bg-slate-50 transition-colors ${isToday ? 'bg-teal-50/40' : ''}`}
                                                    >
                                                        <td className="p-3.5 pl-6 whitespace-nowrap align-middle">
                                                            <div className="flex items-center gap-2">
                                                                <span className={`text-sm font-bold tabular-nums ${isPast ? 'text-slate-600' : 'text-slate-900'}`}>
                                                                    {dateLabel}
                                                                </span>
                                                                {weekday && (
                                                                    <span className="text-xs font-semibold text-slate-500">
                                                                        {weekday}
                                                                    </span>
                                                                )}
                                                                {isToday && (
                                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-200">
                                                                        TODAY
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <div className="text-[11px] font-mono text-slate-500 mt-0.5 tabular-nums">
                                                                {h.holiday_date}
                                                            </div>
                                                        </td>
                                                        <td className={`p-3.5 font-bold align-middle ${isPast ? 'text-slate-600' : 'text-slate-900'}`}>
                                                            {h.name}
                                                        </td>
                                                        <td className="p-3.5 align-middle">
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border ${
                                                                    isNational
                                                                        ? 'bg-slate-100 text-slate-700 border-slate-200'
                                                                        : 'bg-teal-50 text-teal-800 border-teal-200'
                                                                }`}>
                                                                    {isNational ? 'PH National' : 'Local / Custom'}
                                                                </span>
                                                                {!isNational && h.created_by && (
                                                                    <span className="text-xs text-slate-500">
                                                                        by {h.created_by}
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </td>
                                                        <td className="p-3.5 pr-6 text-right align-middle">
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDeleteHoliday(h.id, h.name, h.holiday_date)}
                                                                aria-label={`Remove ${h.name} (${h.holiday_date})`}
                                                                className="text-rose-600 hover:text-rose-800 font-bold text-xs transition-colors"
                                                            >
                                                                Remove
                                                            </button>
                                                        </td>
                                                    </tr>
                                                );
                                            })
                                        )
                                    ) : (
                                        filteredDepts.length === 0 ? (
                                            <tr>
                                                <td colSpan="4" className="p-10 text-center">
                                                    <p className="text-sm font-bold text-slate-700">
                                                        {departments.length === 0
                                                            ? 'No departments or wards found.'
                                                            : 'No departments match your current filters.'}
                                                    </p>
                                                    <p className="text-xs text-slate-500 mt-1">
                                                        {departments.length === 0
                                                            ? 'Click "Add New" to configure a ward, cost center, or department.'
                                                            : 'Try clearing the category or search filters.'}
                                                    </p>
                                                    {departments.length > 0 && hasActiveDeptFilters && (
                                                        <button
                                                            type="button"
                                                            onClick={resetDeptFilters}
                                                            className="mt-3 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors"
                                                        >
                                                            Reset Filters
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ) : (
                                            filteredDepts.map((dept) => (
                                                <tr key={dept.id} className="hover:bg-slate-50 transition-colors">
                                                    <td className="p-3.5 pl-6 font-bold text-slate-800">{dept.name}</td>
                                                    <td className="p-3.5">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span className={`text-xs font-bold px-2.5 py-1 rounded border ${
                                                                dept.category === 'Cost Center'
                                                                    ? 'bg-amber-50 text-amber-800 border-amber-200'
                                                                    : dept.category === 'Ward'
                                                                        ? 'bg-sky-50 text-sky-800 border-sky-200'
                                                                        : dept.category === 'Management'
                                                                            ? 'bg-teal-50 text-teal-800 border-teal-200'
                                                                            : 'bg-slate-100 text-slate-700 border-slate-200'
                                                            }`}>
                                                                {dept.category}
                                                            </span>
                                                            <span className="text-[11px] font-mono tabular-nums font-semibold px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">
                                                                {dept.is_24_7 !== false ? '24/7' : `${dept.open_time || '08:00'}-${dept.close_time || '17:00'}`}
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="p-3.5">
                                                        {Array.isArray(dept.ihomis_ward_codes) && dept.ihomis_ward_codes.length > 0 ? (
                                                            <div className="flex flex-wrap gap-1">
                                                                {dept.ihomis_ward_codes.map((code) => (
                                                                    <span key={code} className="text-[11px] font-mono font-bold px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">
                                                                        {code}
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        ) : dept.name === 'Emergency Room' ? (
                                                            <span className="text-xs text-slate-500 font-medium">ER / ERADM encounters</span>
                                                        ) : dept.name === 'Outpatient' ? (
                                                            <span className="text-xs text-slate-500 font-medium">OPD encounters</span>
                                                        ) : (dept.name === 'ICU' || dept.name === 'NICU') ? (
                                                            <span className="text-xs text-teal-700 font-medium">All admitted wards</span>
                                                        ) : (
                                                            <span className="text-xs text-slate-600">-</span>
                                                        )}
                                                    </td>
                                                    <td className="p-3.5 pr-6 text-right align-middle whitespace-nowrap">
                                                        <div className="inline-flex items-center justify-end gap-2">
                                                            <button
                                                                type="button"
                                                                aria-label={`Edit department ${dept.name}`}
                                                                onClick={() => openDeptModal(dept)}
                                                                className="px-3 py-1.5 min-h-[32px] rounded-md border border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100 font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                            >
                                                                Edit
                                                            </button>
                                                            <button
                                                                type="button"
                                                                aria-label={`Delete department ${dept.name}`}
                                                                onClick={() => handleDeleteDepartment(dept.id, dept.name)}
                                                                className="px-3 py-1.5 min-h-[32px] rounded-md border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 font-bold text-[11px] transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                                                            >
                                                                Delete
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))
                                        )
                                    )}
                                </tbody>
                            </table>
                        )}
                    </div>
                    </>
                    )}
                </div>
                )}
            </div>

            {/* ADD STAFF / ADMIN MODAL */}
            <Modal
                show={isAddUserModalOpen}
                onClose={() => { if (!isSavingUser) setIsAddUserModalOpen(false); }}
                closeable={!isSavingUser}
                maxWidth="md"
                zIndexClass="z-[100]"
            >
                        <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
                            <DialogTitle as="h3" className="font-bold text-slate-900">Add New User / Admin</DialogTitle>
                            <button type="button" aria-label="Close modal" disabled={isSavingUser} onClick={() => setIsAddUserModalOpen(false)} className="text-slate-600 hover:text-rose-700 hover:bg-slate-200/60 p-1.5 min-h-[32px] min-w-[32px] flex items-center justify-center rounded-lg transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <form onSubmit={handleCreateUser} className="p-6 space-y-4">
                            <div>
                                <label htmlFor="admin-add-user-name" className="block text-xs font-bold text-slate-600 uppercase mb-1">Full Name</label>
                                <input id="admin-add-user-name" type="text" value={newUserForm.name} onChange={e => setNewUserForm({...newUserForm, name: e.target.value})} placeholder="e.g. Juan Dela Cruz" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {userErrors.name && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.name}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-add-user-email" className="block text-xs font-bold text-slate-600 uppercase mb-1">Email Address</label>
                                <input id="admin-add-user-email" type="email" value={newUserForm.email} onChange={e => setNewUserForm({...newUserForm, email: e.target.value})} placeholder="staff@hospital.com" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {userErrors.email && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.email}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-add-user-dept" className="block text-xs font-bold text-slate-600 uppercase mb-1">Assigned Role / Department</label>
                                <select id="admin-add-user-dept" value={newUserForm.department} onChange={e => setNewUserForm({...newUserForm, department: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500">
                                    <option value="ICT / Admin">ICT / Admin (Administrator)</option>
                                    <option value="Supervisor">Supervisor (Clinical / Nursing)</option>
                                    <option value="Billing & Claims">Billing & Claims</option>
                                    <option value="Head of Billing & Claims">Head of Billing & Claims</option>
                                    {departments
                                        .filter(dept => !['billing & claims', 'head of billing & claims', 'ict / admin', 'supervisor'].includes(dept.name.trim().toLowerCase()))
                                        .map(dept => (
                                            <option key={dept.id} value={dept.name}>{dept.name} ({dept.category})</option>
                                        ))}
                                </select>
                                {userErrors.department && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.department}</p>}
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label htmlFor="admin-add-user-pw" className="block text-xs font-bold text-slate-600 uppercase mb-1">Password</label>
                                    <input id="admin-add-user-pw" type="password" value={newUserForm.password} onChange={e => setNewUserForm({...newUserForm, password: e.target.value})} placeholder="Min. 8 chars" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                </div>
                                <div>
                                    <label htmlFor="admin-add-user-pw2" className="block text-xs font-bold text-slate-600 uppercase mb-1">Confirm Password</label>
                                    <input id="admin-add-user-pw2" type="password" value={newUserForm.password_confirmation} onChange={e => setNewUserForm({...newUserForm, password_confirmation: e.target.value})} placeholder="Repeat password" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                </div>
                            </div>
                            {userErrors.password && <p className="text-xs text-rose-600 font-medium">{userErrors.password}</p>}
                            <div className="pt-4 flex justify-end gap-2 border-t border-slate-100">
                                <button type="button" disabled={isSavingUser} onClick={() => setIsAddUserModalOpen(false)} className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors disabled:opacity-50">Cancel</button>
                                <button type="submit" disabled={isSavingUser} className="px-4 py-2 text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 rounded-lg shadow-sm transition-colors disabled:opacity-50">
                                    {isSavingUser ? 'Creating...' : 'Create Account'}
                                </button>
                            </div>
                        </form>
            </Modal>

            {/* EDIT STAFF MODAL */}
            <Modal
                show={Boolean(editingUser)}
                onClose={() => { if (!isSavingUser) setEditingUser(null); }}
                closeable={!isSavingUser}
                maxWidth="md"
                zIndexClass="z-[100]"
            >
                        <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
                            <DialogTitle as="h3" className="font-bold text-slate-900">Edit Staff Account</DialogTitle>
                            <button type="button" aria-label="Close modal" disabled={isSavingUser} onClick={() => setEditingUser(null)} className="text-slate-600 hover:text-rose-700 hover:bg-slate-200/60 p-1.5 min-h-[32px] min-w-[32px] flex items-center justify-center rounded-lg transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <form onSubmit={handleUpdateUser} className="p-6 space-y-4">
                            <div>
                                <label htmlFor="admin-edit-user-name" className="block text-xs font-bold text-slate-600 uppercase mb-1">Full Name</label>
                                <input id="admin-edit-user-name" type="text" value={editForm.name} onChange={e => setEditForm({...editForm, name: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {userErrors.name && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.name}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-edit-user-email" className="block text-xs font-bold text-slate-600 uppercase mb-1">Email Address</label>
                                <input id="admin-edit-user-email" type="email" value={editForm.email} onChange={e => setEditForm({...editForm, email: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {userErrors.email && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.email}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-edit-user-dept" className="block text-xs font-bold text-slate-600 uppercase mb-1">Assigned Department / Ward</label>
                                <select id="admin-edit-user-dept" value={editForm.department} onChange={e => setEditForm({...editForm, department: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500">
                                    <option value="ICT / Admin">ICT / Admin</option>
                                    <option value="Supervisor">Supervisor</option>
                                    <option value="Billing & Claims">Billing & Claims</option>
                                    <option value="Head of Billing & Claims">Head of Billing & Claims</option>
                                    {departments
                                        .filter(dept => !['billing & claims', 'head of billing & claims', 'ict / admin', 'supervisor'].includes(dept.name.trim().toLowerCase()))
                                        .map(dept => (
                                            <option key={dept.id} value={dept.name}>{dept.name}</option>
                                        ))}
                                </select>
                            </div>
                            <div>
                                <label htmlFor="admin-edit-user-pw" className="block text-xs font-bold text-slate-600 uppercase mb-1">New Password <span className="text-slate-600 font-normal lowercase">(leave blank to keep current)</span></label>
                                <input id="admin-edit-user-pw" type="password" value={editForm.password} onChange={e => setEditForm({...editForm, password: e.target.value})} placeholder="Optional new password" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" />
                                {userErrors.password && <p className="text-xs text-rose-600 mt-1 font-medium">{userErrors.password}</p>}
                            </div>
                            <div className="pt-4 flex justify-end gap-2 border-t border-slate-100">
                                <button type="button" disabled={isSavingUser} onClick={() => setEditingUser(null)} className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors disabled:opacity-50">Cancel</button>
                                <button type="submit" disabled={isSavingUser} className="px-4 py-2 text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 rounded-lg shadow-sm transition-colors disabled:opacity-50">
                                    {isSavingUser ? 'Saving...' : 'Save Changes'}
                                </button>
                            </div>
                        </form>
            </Modal>

            {/* ADD/EDIT DEPARTMENT MODAL */}
            <Modal
                show={isDeptModalOpen}
                onClose={() => { if (!isSavingDept) setIsDeptModalOpen(false); }}
                closeable={!isSavingDept}
                maxWidth="md"
                zIndexClass="z-[100]"
            >
                        <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
                            <DialogTitle as="h3" className="font-bold text-slate-900">{editingDept ? 'Edit Department' : 'Add New Department'}</DialogTitle>
                            <button type="button" aria-label="Close modal" disabled={isSavingDept} onClick={() => setIsDeptModalOpen(false)} className="text-slate-600 hover:text-rose-700 hover:bg-slate-200/60 p-1.5 min-h-[32px] min-w-[32px] flex items-center justify-center rounded-lg transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <form onSubmit={handleSaveDepartment} className="p-6 space-y-4">
                            <div>
                                <label htmlFor="admin-dept-name" className="block text-xs font-bold text-slate-600 uppercase mb-1">Department / Ward Name</label>
                                <input id="admin-dept-name" type="text" value={deptForm.name} onChange={e => setDeptForm({...deptForm, name: e.target.value})} placeholder="e.g. Pediatrics Ward" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {deptErrors.name && <p className="text-xs text-rose-600 mt-1 font-medium">{deptErrors.name}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-dept-category" className="block text-xs font-bold text-slate-600 uppercase mb-1">Category</label>
                                <select id="admin-dept-category" value={deptForm.category} onChange={e => setDeptForm({...deptForm, category: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500">
                                    <option value="Ward">Ward / Clinical Station</option>
                                    <option value="Cost Center">Cost Center</option>
                                    <option value="System">System Administration</option>
                                </select>
                                {deptErrors.category && <p className="text-xs text-rose-600 mt-1 font-medium">{deptErrors.category}</p>}
                            </div>
                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-2.5">
                                <label htmlFor="admin-dept-24-7" className="flex items-center gap-2 text-xs font-bold text-slate-700 cursor-pointer">
                                    <input
                                        id="admin-dept-24-7"
                                        type="checkbox"
                                        checked={Boolean(deptForm.is_24_7)}
                                        onChange={(e) => setDeptForm({ ...deptForm, is_24_7: e.target.checked })}
                                        className="rounded border-slate-300 text-teal-600 focus:ring-teal-500"
                                    />
                                    <span>Operates 24/7 (uncheck to set scheduled office hours)</span>
                                </label>
                                {!deptForm.is_24_7 && (
                                    <div className="grid grid-cols-2 gap-3 pt-1">
                                        <div>
                                            <label htmlFor="admin-dept-open" className="block text-[11px] font-bold uppercase text-slate-500 mb-1">Open Time</label>
                                            <input
                                                id="admin-dept-open"
                                                type="time"
                                                value={deptForm.open_time || ''}
                                                onChange={(e) => setDeptForm({ ...deptForm, open_time: e.target.value })}
                                                className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs font-mono bg-white"
                                            />
                                        </div>
                                        <div>
                                            <label htmlFor="admin-dept-close" className="block text-[11px] font-bold uppercase text-slate-500 mb-1">Close Time</label>
                                            <input
                                                id="admin-dept-close"
                                                type="time"
                                                value={deptForm.close_time || ''}
                                                onChange={(e) => setDeptForm({ ...deptForm, close_time: e.target.value })}
                                                className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs font-mono bg-white"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                            {deptForm.category === 'Ward' && ihomisWards.length > 0 && (
                                <div>
                                    <span className="block text-xs font-bold text-slate-600 uppercase mb-1">Mapped iHOMIS Wards (hward)</span>
                                    <div className="max-h-44 overflow-y-auto border border-slate-200 rounded-lg p-2 space-y-1 bg-slate-50">
                                        {ihomisWards.map((hw) => {
                                            const checked = (deptForm.ihomis_ward_codes || []).includes(hw.wardcode);
                                            return (
                                                <label key={hw.wardcode} className="flex items-center justify-between gap-2 px-2 py-1 rounded hover:bg-white cursor-pointer text-xs">
                                                    <span className="flex items-center gap-2">
                                                        <input
                                                            type="checkbox"
                                                            checked={checked}
                                                            onChange={(e) => {
                                                                const current = deptForm.ihomis_ward_codes || [];
                                                                const next = e.target.checked
                                                                    ? [...current, hw.wardcode]
                                                                    : current.filter((c) => c !== hw.wardcode);
                                                                setDeptForm({ ...deptForm, ihomis_ward_codes: next });
                                                            }}
                                                            className="rounded border-slate-300 text-teal-600 focus:ring-teal-500"
                                                        />
                                                        <span className="font-mono font-bold text-slate-700">{hw.wardcode}</span>
                                                        <span className="text-slate-600">{hw.wardname}</span>
                                                    </span>
                                                    <span className={`text-[11px] font-bold px-1.5 py-0.5 rounded ${hw.wardstat === 'A' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600'}`}>
                                                        {hw.wardstat === 'A' ? 'Active' : 'Inactive'}
                                                    </span>
                                                </label>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                            <div className="pt-4 flex justify-end gap-2 border-t border-slate-100">
                                <button type="button" disabled={isSavingDept} onClick={() => setIsDeptModalOpen(false)} className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors disabled:opacity-50">Cancel</button>
                                <button type="submit" disabled={isSavingDept} className="px-4 py-2 text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 rounded-lg shadow-sm transition-colors disabled:opacity-50">
                                    {isSavingDept ? 'Saving...' : 'Save Department'}
                                </button>
                            </div>
                        </form>
            </Modal>

            {/* ADD HOLIDAY MODAL */}
            <Modal
                show={isHolidayModalOpen}
                onClose={() => { if (!isSavingHoliday) setIsHolidayModalOpen(false); }}
                closeable={!isSavingHoliday}
                maxWidth="md"
                zIndexClass="z-[100]"
            >
                        <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
                            <DialogTitle as="h3" className="font-bold text-slate-900">Add Holiday (Local / National)</DialogTitle>
                            <button type="button" aria-label="Close modal" disabled={isSavingHoliday} onClick={() => setIsHolidayModalOpen(false)} className="text-slate-600 hover:text-rose-700 hover:bg-slate-200/60 p-1.5 min-h-[32px] min-w-[32px] flex items-center justify-center rounded-lg transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <form onSubmit={handleSaveHoliday} className="p-6 space-y-4">
                            <div>
                                <label htmlFor="admin-holiday-date" className="block text-xs font-bold text-slate-600 uppercase mb-1">Holiday Date</label>
                                <input id="admin-holiday-date" type="date" value={holidayForm.holiday_date} onChange={e => setHolidayForm({...holidayForm, holiday_date: e.target.value})} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {holidayErrors.holiday_date && <p className="text-xs text-rose-600 mt-1 font-medium">{holidayErrors.holiday_date}</p>}
                            </div>
                            <div>
                                <label htmlFor="admin-holiday-name" className="block text-xs font-bold text-slate-600 uppercase mb-1">Holiday Name / Occasion</label>
                                <input id="admin-holiday-name" type="text" value={holidayForm.name} onChange={e => setHolidayForm({...holidayForm, name: e.target.value})} placeholder="e.g. Roxas City Fiesta / Local Holiday" className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm focus:ring-teal-500 focus:border-teal-500" required />
                                {holidayErrors.name && <p className="text-xs text-rose-600 mt-1 font-medium">{holidayErrors.name}</p>}
                            </div>
                            <p className="text-xs text-slate-500">
                                Credit and Collection will be treated as closed on this date, unlocking Billing &amp; Claims off-hours clearance for the entire day.
                            </p>
                            <div className="pt-4 flex justify-end gap-2 border-t border-slate-100">
                                <button type="button" disabled={isSavingHoliday} onClick={() => setIsHolidayModalOpen(false)} className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors disabled:opacity-50">Cancel</button>
                                <button type="submit" disabled={isSavingHoliday} className="px-4 py-2 text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 rounded-lg shadow-sm transition-colors disabled:opacity-50">
                                    {isSavingHoliday ? 'Saving...' : 'Save Holiday'}
                                </button>
                            </div>
                        </form>
            </Modal>

            <EditTransactionModal
                editingPatient={editingPatient}
                form={patientEditForm}
                setForm={setPatientEditForm}
                wardOptions={wardOptions}
                isSaving={isSavingPatient}
                onClose={() => setEditingPatient(null)}
                onSubmit={handleUpdatePatient}
                badgeLabel="Patient Routing Edit"
                zIndexClass="z-[150]"
                radioPrefix="admin"
            />

            <Modal
                show={Boolean(undoClearanceTarget)}
                onClose={() => { if (!isUndoingClearance) setUndoClearanceTarget(null); }}
                closeable={!isUndoingClearance}
                maxWidth="md"
                zIndexClass="z-[150]"
            >
                {undoClearanceTarget && (
                    <>
                        <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
                            <div>
                                <DialogTitle as="h3" className="font-bold text-slate-900">Undo Station Clearance</DialogTitle>
                                <p className="text-xs text-slate-600 mt-0.5">
                                    {undoClearanceTarget.patient_name} ({undoClearanceTarget.hospital_number})
                                </p>
                            </div>
                            <button
                                type="button"
                                aria-label="Close modal"
                                disabled={isUndoingClearance}
                                onClick={() => setUndoClearanceTarget(null)}
                                className="text-slate-600 hover:text-rose-700 hover:bg-slate-200/60 p-1.5 min-h-[32px] min-w-[32px] flex items-center justify-center rounded-lg transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                            >
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <form onSubmit={handleSubmitUndoClearance} className="p-6 space-y-4">
                            {undoClearanceError && (
                                <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-800">
                                    {undoClearanceError}
                                </div>
                            )}

                            {undoClearanceTarget.overall_status === 'Archived' && (
                                <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">
                                    This patient is currently Archived (received by Billing). Undoing clearance will return them to Routing in Progress and clear Billing receipt timestamps.
                                </div>
                            )}

                            <div className="flex items-center justify-between">
                                <span className="text-xs font-bold text-slate-600 uppercase">Select stations to un-clear</span>
                                <div className="flex items-center gap-2 text-xs font-bold">
                                    <button
                                        type="button"
                                        onClick={() => setUndoSelectedDepts([...(undoClearanceTarget.cleared_departments || [])])}
                                        className="text-teal-700 hover:underline"
                                    >
                                        Select All
                                    </button>
                                    <span className="text-slate-300">|</span>
                                    <button
                                        type="button"
                                        onClick={() => setUndoSelectedDepts([])}
                                        className="text-slate-600 hover:underline"
                                    >
                                        Clear
                                    </button>
                                </div>
                            </div>

                            <div className="space-y-2 max-h-60 overflow-y-auto pr-1">
                                {(undoClearanceTarget.cleared_departments || []).map((dept) => {
                                    const checked = undoSelectedDepts.includes(dept);
                                    return (
                                        <label
                                            key={dept}
                                            className={`flex items-center justify-between px-3 py-2 rounded-lg border cursor-pointer transition-colors ${
                                                checked
                                                    ? 'bg-orange-50 border-orange-300 text-orange-950'
                                                    : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                                            }`}
                                        >
                                            <span className="text-sm font-semibold">{dept}</span>
                                            <input
                                                type="checkbox"
                                                checked={checked}
                                                onChange={() => toggleUndoDepartment(dept)}
                                                className="h-4 w-4 rounded border-slate-300 text-orange-600 focus:ring-orange-500"
                                            />
                                        </label>
                                    );
                                })}
                            </div>

                            <div className="pt-4 flex justify-end gap-2 border-t border-slate-100">
                                <button
                                    type="button"
                                    disabled={isUndoingClearance}
                                    onClick={() => setUndoClearanceTarget(null)}
                                    className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors disabled:opacity-50"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={isUndoingClearance || undoSelectedDepts.length === 0}
                                    className="px-4 py-2 text-sm font-bold text-white bg-orange-600 hover:bg-orange-700 rounded-lg shadow-sm transition-colors disabled:opacity-50"
                                >
                                    {isUndoingClearance ? 'Undoing...' : `Undo Selected (${undoSelectedDepts.length})`}
                                </button>
                            </div>
                        </form>
                    </>
                )}
            </Modal>

            <ConfirmDialog
                show={Boolean(confirmState)}
                onClose={() => { if (!isConfirmRunning) setConfirmState(null); }}
                onConfirm={confirmState?.onConfirm}
                title={confirmState?.title || 'Confirm Action'}
                message={confirmState?.message || ''}
                confirmLabel={confirmState?.confirmLabel || 'Confirm'}
                tone={confirmState?.tone || 'danger'}
                loading={isConfirmRunning}
            />

            {printingF07 && (
                <iframe
                    key={`${printingF07.enccode}-${printingF07.seq}`}
                    src={`/print-clearance/document?enccode=${encodeURIComponent(printingF07.enccode)}`}
                    onLoad={() => {
                        clearTimeout(printFallbackTimerRef.current);
                        setTimeout(() => setPreparingPrintEnccode(null), 900);
                    }}
                    onError={() => {
                        clearTimeout(printFallbackTimerRef.current);
                        setPreparingPrintEnccode(null);
                        showToast('Failed to load F07 print document.', true);
                    }}
                    style={{
                        position: 'fixed',
                        top: '-10000px',
                        left: '-10000px',
                        width: '8.5in',
                        height: '5.5in',
                        border: 'none',
                    }}
                    title="Admin F07 Print Frame"
                />
            )}

            {/* SLIDING TOAST NOTIFICATION */}
            {toast && (
                <div
                    role={toast.isError ? 'alert' : 'status'}
                    className={`fixed top-6 right-6 z-[200] flex items-center text-white px-5 py-3.5 rounded-xl shadow-2xl animate-slide-in-top motion-reduce:animate-none ${
                        toast.isError ? 'bg-rose-600' : 'bg-teal-600'
                    }`}
                >
                    <div className={`rounded-full p-1 mr-3 ${toast.isError ? 'bg-rose-500' : 'bg-teal-500'}`}>
                        {toast.isError ? (
                            <svg className="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12"></path></svg>
                        ) : (
                            <svg className="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M5 13l4 4L19 7"></path></svg>
                        )}
                    </div>
                    <span className="font-bold text-sm tracking-wide">{toast.text}</span>
                    <button
                        type="button"
                        aria-label="Dismiss notification"
                        onClick={() => setToast(null)}
                        className={`ml-4 transition-colors ${toast.isError ? 'text-rose-200 hover:text-white' : 'text-teal-200 hover:text-white'}`}
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
            )}
        </PortalLayout>
    );
}