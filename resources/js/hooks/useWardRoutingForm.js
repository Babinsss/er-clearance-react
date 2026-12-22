import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { formatArrivalInputValue } from '@/utils/clearanceRouting';

function createEmptyForm(searchQuery = '', patient = null, targetWard = '', includeAdditionalClearance = false) {
    return {
        hospital_number: searchQuery || '',
        patient_name: patient?.name || '',
        arrival_datetime: formatArrivalInputValue(patient?.arrival_datetime, targetWard),
        disposition: patient?.disposition || '',
        is_oecb: '',
        is_for_procedure: '',
        procedure_type: '',
        has_oxygen: '',
        oxygen_remarks: '',
        ...(includeAdditionalClearance ? { requires_or: false, requires_nicu: false, requires_hdu: false } : {}),
    };
}

export default function useWardRoutingForm({
    targetWard,
    searchUrl = '/',
    searchQuery = '',
    patient = null,
    activeQueue = [],
    clearedQueue = [],
    includeRoomWardInPayload = false,
    includeAdditionalClearance = false,
    includeDiagnosisInSearch = false,
    includeErFlagsInPayload = true,
    onSuccess,
    onError,
}) {
    const [activeTab, setActiveTab] = useState('active');
    const [queueSearch, setQueueSearch] = useState('');
    const [isRouting, setIsRouting] = useState(false);
    const [isSearching, setIsSearching] = useState(false);
    const [showOxygenModal, setShowOxygenModal] = useState(false);
    const [highlightedEnccode, setHighlightedEnccode] = useState(null);

    const cardRefs = useRef({});
    const prevPatientCode = useRef(null);
    const suppressedSearchRef = useRef(null);

    const [form, setForm] = useState(() =>
        createEmptyForm(searchQuery, patient, targetWard, includeAdditionalClearance)
    );

    const suppressNextAutoSearch = (hospitalNumber) => {
        suppressedSearchRef.current = hospitalNumber;
    };

    useEffect(() => {
        if (suppressedSearchRef.current !== null && form.hospital_number === suppressedSearchRef.current) {
            setIsSearching(false);
            return;
        }

        suppressedSearchRef.current = null;

        if (patient?.enccode && searchQuery === patient.enccode && form.hospital_number === (patient.hpercode || '')) {
            setIsSearching(false);
            return;
        }

        if (form.hospital_number.length > 5 && form.hospital_number !== searchQuery) {
            setIsSearching(true);
            const timer = setTimeout(() => {
                router.get(searchUrl, { search: form.hospital_number }, {
                    preserveState: true,
                    preserveScroll: true,
                    onFinish: () => setIsSearching(false),
                });
            }, 500);

            return () => clearTimeout(timer);
        }

        if (form.hospital_number.length <= 5) {
            setIsSearching(false);
        }
    }, [form.hospital_number, searchQuery, searchUrl, patient?.enccode, patient?.hpercode]);

    useEffect(() => {
        if (patient) {
            if (patient.enccode !== prevPatientCode.current) {
                setForm((prev) => ({
                    ...prev,
                    patient_name: patient.name,
                    arrival_datetime: formatArrivalInputValue(patient.arrival_datetime, targetWard),
                    disposition: patient.disposition || '',
                    is_oecb: '',
                    is_for_procedure: '',
                    procedure_type: '',
                    has_oxygen: '',
                    oxygen_remarks: '',
                    ...(includeAdditionalClearance
                        ? {
                            requires_or: Boolean(patient.requires_or),
                            requires_nicu: Boolean(patient.requires_nicu),
                            requires_hdu: Boolean(patient.requires_hdu),
                        }
                        : {}),
                }));
                prevPatientCode.current = patient.enccode;
                setIsSearching(false);
            }
        } else {
            if (prevPatientCode.current !== null) {
                setForm((prev) => ({
                    ...prev,
                    patient_name: '',
                    arrival_datetime: '',
                    disposition: '',
                    is_oecb: '',
                    is_for_procedure: '',
                    procedure_type: '',
                    has_oxygen: '',
                    oxygen_remarks: '',
                    ...(includeAdditionalClearance ? { requires_or: false, requires_nicu: false, requires_hdu: false } : {}),
                }));
            }
            prevPatientCode.current = null;
        }
    }, [patient, targetWard, includeAdditionalClearance]);

    useEffect(() => {
        if (!highlightedEnccode) return;
        const timer = setTimeout(() => setHighlightedEnccode(null), 3500);
        return () => clearTimeout(timer);
    }, [highlightedEnccode]);

    const handleOxygenToggle = (e) => {
        const val = e.target.value;
        setForm((prev) => ({
            ...prev,
            has_oxygen: val,
            ...(val === 'Yes' ? {} : { oxygen_remarks: '' }),
        }));
        if (val === 'Yes') {
            setShowOxygenModal(true);
        }
    };

    const handleRoutePatient = (e) => {
        e.preventDefault();
        setIsRouting(true);

        const payload = {
            enccode: patient?.enccode,
            hospital_number: form.hospital_number,
            patient_name: form.patient_name,
            arrival_datetime: form.arrival_datetime,
            disposition: form.disposition,
        };

        if (includeRoomWardInPayload) {
            payload.room_ward = targetWard;
        }

        if (includeErFlagsInPayload) {
            payload.is_oecb = form.is_oecb === 'Yes';
            payload.is_for_procedure = form.is_oecb === 'No' && form.is_for_procedure === 'Yes';
            payload.procedure_type = payload.is_for_procedure ? form.procedure_type : '';
            payload.has_oxygen = form.has_oxygen === 'Yes';
            payload.oxygen_remarks = form.oxygen_remarks;
        }

        if (includeAdditionalClearance) {
            payload.requires_or = Boolean(form.requires_or);
            payload.requires_nicu = Boolean(form.requires_nicu);
            payload.requires_hdu = Boolean(form.requires_hdu);
        }

        router.post('/transactions', payload, {
            preserveScroll: true,
            onSuccess: () => {
                setIsRouting(false);
                prevPatientCode.current = null;
                setForm(createEmptyForm('', null, targetWard, includeAdditionalClearance));
                onSuccess?.();
            },
            onError: (errors) => {
                setIsRouting(false);
                onError?.(errors);
            },
        });
    };

    const displayQueue = activeTab === 'active' ? activeQueue : clearedQueue;
    const trimmedQueueSearch = queueSearch.trim().toLowerCase();
    const filteredDisplayQueue = trimmedQueueSearch
        ? displayQueue.filter((tx) =>
            (tx.patient_name || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.hospital_number || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.enccode || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.disposition || '').toLowerCase().includes(trimmedQueueSearch) ||
            (includeDiagnosisInSearch && (tx.diagnosis || '').toLowerCase().includes(trimmedQueueSearch))
        )
        : displayQueue;

    const hasSearchedNoMatch = Boolean(
        !isSearching &&
        searchQuery &&
        patient === null &&
        form.hospital_number.trim() === searchQuery.trim()
    );

    const routedInActive = patient?.is_routed ? activeQueue.find((tx) => tx.enccode === patient.enccode) : null;
    const routedInCleared = patient?.is_routed ? clearedQueue.find((tx) => tx.enccode === patient.enccode) : null;
    const routedInQueue = Boolean(routedInActive || routedInCleared);

    const handleViewInQueue = () => {
        if (!patient?.enccode) return;
        setQueueSearch('');
        setActiveTab(routedInCleared ? 'completed' : 'active');
        setHighlightedEnccode(patient.enccode);
        setTimeout(() => {
            const el = cardRefs.current[patient.enccode];
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }, 80);
    };

    return {
        activeTab,
        setActiveTab,
        queueSearch,
        setQueueSearch,
        isRouting,
        isSearching,
        showOxygenModal,
        setShowOxygenModal,
        highlightedEnccode,
        setHighlightedEnccode,
        cardRefs,
        form,
        setForm,
        handleOxygenToggle,
        handleRoutePatient,
        trimmedQueueSearch,
        filteredDisplayQueue,
        hasSearchedNoMatch,
        routedInQueue,
        handleViewInQueue,
        suppressNextAutoSearch,
    };
}
