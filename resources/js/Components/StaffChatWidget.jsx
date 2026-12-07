import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

const SOUND_STORAGE_KEY = 'rmph_chat_sound';
const DESKTOP_NOTIF_STORAGE_KEY = 'rmph_chat_desktop_notif';

function getInitials(name) {
    return (name || 'U')
        .split(' ')
        .filter(Boolean)
        .map((part) => part[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

function playNotificationChime() {
    if (typeof window === 'undefined') return;
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;

    try {
        const ctx = new AudioCtx();
        const now = ctx.currentTime;

        const playTone = (freq, startOffset, duration) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(freq, now + startOffset);
            gain.gain.setValueAtTime(0.001, now + startOffset);
            gain.gain.exponentialRampToValueAtTime(0.06, now + startOffset + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.001, now + startOffset + duration);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + startOffset);
            osc.stop(now + startOffset + duration);
        };

        playTone(740, 0, 0.14);
        playTone(987.77, 0.12, 0.18);

        setTimeout(() => {
            ctx.close().catch(() => {});
        }, 500);
    } catch {
        // Ignore browser autoplay restrictions
    }
}

export default function StaffChatWidget({ currentUser }) {
    const [isOpen, setIsOpen] = useState(false);
    const [onlineUsers, setOnlineUsers] = useState([]);
    const [recentOfflineContacts, setRecentOfflineContacts] = useState([]);
    const [totalUnread, setTotalUnread] = useState(0);
    const [searchQuery, setSearchQuery] = useState('');

    const [activePeer, setActivePeer] = useState(null);
    const [messages, setMessages] = useState([]);
    const [loadingMessages, setLoadingMessages] = useState(false);
    const [draft, setDraft] = useState('');
    const [sending, setSending] = useState(false);
    const [errorMessage, setErrorMessage] = useState('');
    const [incomingToast, setIncomingToast] = useState(null);

    const [soundEnabled, setSoundEnabled] = useState(() => {
        if (typeof window === 'undefined') return true;
        return window.localStorage.getItem(SOUND_STORAGE_KEY) !== 'false';
    });

    const [desktopNotifEnabled, setDesktopNotifEnabled] = useState(() => {
        if (typeof window === 'undefined' || typeof Notification === 'undefined') return false;
        return (
            Notification.permission === 'granted' &&
            window.localStorage.getItem(DESKTOP_NOTIF_STORAGE_KEY) !== 'false'
        );
    });

    const isMountedRef = useRef(true);
    const isOpenRef = useRef(false);
    const activePeerRef = useRef(null);
    const activePeerIdRef = useRef(null);
    const messagesContainerRef = useRef(null);
    const lastMessageIdRef = useRef(null);
    const inputRef = useRef(null);
    const hasInitializedSummaryRef = useRef(false);
    const previousUnreadMapRef = useRef(new Map());
    const toastTimerRef = useRef(null);
    const soundEnabledRef = useRef(soundEnabled);
    const desktopNotifEnabledRef = useRef(desktopNotifEnabled);

    useEffect(() => {
        isOpenRef.current = isOpen;
    }, [isOpen]);

    useEffect(() => {
        activePeerRef.current = activePeer;
        activePeerIdRef.current = activePeer?.id ?? null;
    }, [activePeer]);

    useEffect(() => {
        soundEnabledRef.current = soundEnabled;
    }, [soundEnabled]);

    useEffect(() => {
        desktopNotifEnabledRef.current = desktopNotifEnabled;
    }, [desktopNotifEnabled]);

    useEffect(() => {
        isMountedRef.current = true;
        return () => {
            isMountedRef.current = false;
            if (toastTimerRef.current) {
                clearTimeout(toastTimerRef.current);
            }
            if (typeof document !== 'undefined') {
                document.title = document.title.replace(/^\(\d+\)\s+/, '');
            }
        };
    }, []);

    useEffect(() => {
        if (typeof document === 'undefined') return;
        const cleanTitle = document.title.replace(/^\(\d+\)\s+/, '');
        document.title = totalUnread > 0 ? `(${totalUnread}) ${cleanTitle}` : cleanTitle;
    }, [totalUnread]);

    const scrollToBottom = useCallback(() => {
        const container = messagesContainerRef.current;
        if (!container) return;
        container.scrollTop = container.scrollHeight;
    }, []);

    const dismissToast = useCallback(() => {
        if (toastTimerRef.current) {
            clearTimeout(toastTimerRef.current);
            toastTimerRef.current = null;
        }
        setIncomingToast(null);
    }, []);

    const openConversation = useCallback(
        (peer) => {
            if (!peer || !peer.id || peer.id === currentUser?.id) return;
            lastMessageIdRef.current = null;
            setActivePeer(peer);
            setIsOpen(true);
            setErrorMessage('');
            dismissToast();
            requestAnimationFrame(() => inputRef.current?.focus());
        },
        [currentUser?.id, dismissToast],
    );

    const triggerIncomingNotification = useCallback(
        (peer, bodyText) => {
            if (!peer) return;

            if (soundEnabledRef.current) {
                playNotificationChime();
            }

            const viewingSameThread =
                isOpenRef.current &&
                activePeerIdRef.current === peer.id &&
                typeof document !== 'undefined' &&
                !document.hidden;

            if (!viewingSameThread) {
                const preview = (bodyText || 'New message').trim();
                setIncomingToast({
                    peer,
                    preview: preview.length > 90 ? `${preview.slice(0, 87)}...` : preview,
                });
                if (toastTimerRef.current) {
                    clearTimeout(toastTimerRef.current);
                }
                toastTimerRef.current = setTimeout(() => {
                    if (isMountedRef.current) {
                        setIncomingToast(null);
                    }
                }, 6000);
            }

            if (
                desktopNotifEnabledRef.current &&
                typeof Notification !== 'undefined' &&
                Notification.permission === 'granted' &&
                typeof document !== 'undefined' &&
                (document.hidden || !document.hasFocus())
            ) {
                try {
                    const notification = new Notification(
                        `${peer.name}${peer.department ? ` (${peer.department})` : ''}`,
                        {
                            body: (bodyText || 'Sent you a message').slice(0, 140),
                            tag: `rmph-chat-${peer.id}`,
                        },
                    );
                    notification.onclick = () => {
                        window.focus();
                        openConversation(peer);
                        notification.close();
                    };
                } catch {
                    // Ignore Notification constructor errors on restricted contexts
                }
            }
        },
        [openConversation],
    );

    const fetchSummary = useCallback(
        async ({ allowHidden = false } = {}) => {
            if (!allowHidden && typeof document !== 'undefined' && document.hidden) return;
            try {
                const { data } = await window.axios.get(route('chat.summary'));
                if (!isMountedRef.current) return;

                const nextOnline = Array.isArray(data.online_users) ? data.online_users : [];
                const nextOffline = Array.isArray(data.recent_offline_contacts)
                    ? data.recent_offline_contacts
                    : [];
                const allContacts = [...nextOnline, ...nextOffline];

                if (!hasInitializedSummaryRef.current) {
                    const initialMap = new Map();
                    allContacts.forEach((contact) => {
                        initialMap.set(contact.id, Number(contact.unread_count || 0));
                    });
                    previousUnreadMapRef.current = initialMap;
                    hasInitializedSummaryRef.current = true;
                } else {
                    const prevMap = previousUnreadMapRef.current;
                    const nextMap = new Map();
                    let latestAlertContact = null;

                    allContacts.forEach((contact) => {
                        const nextCount = Number(contact.unread_count || 0);
                        const prevCount = prevMap.get(contact.id) || 0;
                        nextMap.set(contact.id, nextCount);

                        const isActiveVisibleThread =
                            isOpenRef.current &&
                            activePeerIdRef.current === contact.id &&
                            typeof document !== 'undefined' &&
                            !document.hidden;

                        if (nextCount > prevCount && !isActiveVisibleThread && !latestAlertContact) {
                            latestAlertContact = contact;
                        }
                    });

                    previousUnreadMapRef.current = nextMap;

                    if (latestAlertContact) {
                        triggerIncomingNotification(
                            latestAlertContact,
                            latestAlertContact.last_message || 'New message',
                        );
                    }
                }

                setOnlineUsers(nextOnline);
                setRecentOfflineContacts(nextOffline);
                setTotalUnread(Number(data.total_unread || 0));
            } catch {
                // Keep background polling silent so active workflows are never interrupted
            }
        },
        [triggerIncomingNotification],
    );

    const fetchMessages = useCallback(
        async (peerId, { initialLoad = false } = {}) => {
            if (!peerId) return;
            if (initialLoad) {
                setLoadingMessages(true);
                setErrorMessage('');
            }
            try {
                const { data } = await window.axios.get(route('chat.messages', peerId), {
                    params: { mark_read: isOpenRef.current ? 1 : 0 },
                });
                if (!isMountedRef.current || activePeerIdRef.current !== peerId) return;

                const nextMessages = Array.isArray(data.messages) ? data.messages : [];
                const newestMsg = nextMessages.length > 0 ? nextMessages[nextMessages.length - 1] : null;
                const newestId = newestMsg ? newestMsg.id : null;
                const hadNewMessage = newestId !== null && newestId !== lastMessageIdRef.current;

                const container = messagesContainerRef.current;
                const wasNearBottom = container
                    ? container.scrollHeight - container.scrollTop - container.clientHeight < 90
                    : true;

                if (data.peer) {
                    setActivePeer(data.peer);
                }
                setMessages(nextMessages);
                lastMessageIdRef.current = newestId;

                if (
                    hadNewMessage &&
                    !initialLoad &&
                    newestMsg &&
                    newestMsg.sender_id === peerId &&
                    typeof document !== 'undefined' &&
                    (document.hidden || !document.hasFocus() || !isOpenRef.current)
                ) {
                    triggerIncomingNotification(data.peer || activePeerRef.current, newestMsg.body);
                }

                if (initialLoad || (hadNewMessage && wasNearBottom)) {
                    requestAnimationFrame(() => scrollToBottom());
                }

                if (isOpenRef.current) {
                    fetchSummary();
                }
            } catch {
                if (initialLoad && isMountedRef.current && activePeerIdRef.current === peerId) {
                    setErrorMessage('Could not load conversation.');
                }
            } finally {
                if (initialLoad && isMountedRef.current && activePeerIdRef.current === peerId) {
                    setLoadingMessages(false);
                }
            }
        },
        [fetchSummary, scrollToBottom, triggerIncomingNotification],
    );

    const activePeerId = activePeer?.id ?? null;

    useEffect(() => {
        if (!isOpen || !activePeerId) return;
        fetchMessages(activePeerId, { initialLoad: true });
    }, [activePeerId, fetchMessages, isOpen]);

    useEffect(() => {
        if (!currentUser?.id) return;

        fetchSummary();

        const intervalMs = isOpen ? 4000 : 12000;
        const timer = setInterval(() => {
            const allowBackgroundDesktopPoll =
                desktopNotifEnabledRef.current &&
                typeof Notification !== 'undefined' &&
                Notification.permission === 'granted';

            if (document.hidden && !allowBackgroundDesktopPoll) return;

            fetchSummary({ allowHidden: allowBackgroundDesktopPoll });
            if (!document.hidden && isOpen && activePeerIdRef.current) {
                fetchMessages(activePeerIdRef.current, { initialLoad: false });
            }
        }, intervalMs);

        const handleVisibilityChange = () => {
            if (!document.hidden) {
                fetchSummary();
                if (isOpen && activePeerIdRef.current) {
                    fetchMessages(activePeerIdRef.current, { initialLoad: false });
                }
            }
        };

        document.addEventListener('visibilitychange', handleVisibilityChange);
        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', handleVisibilityChange);
        };
    }, [currentUser?.id, fetchMessages, fetchSummary, isOpen]);

    const toggleSound = () => {
        const next = !soundEnabled;
        setSoundEnabled(next);
        if (typeof window !== 'undefined') {
            window.localStorage.setItem(SOUND_STORAGE_KEY, String(next));
        }
        if (next) {
            playNotificationChime();
        }
    };

    const toggleDesktopNotif = async () => {
        if (typeof Notification === 'undefined') return;

        if (desktopNotifEnabled) {
            setDesktopNotifEnabled(false);
            window.localStorage.setItem(DESKTOP_NOTIF_STORAGE_KEY, 'false');
            return;
        }

        if (Notification.permission === 'granted') {
            setDesktopNotifEnabled(true);
            window.localStorage.setItem(DESKTOP_NOTIF_STORAGE_KEY, 'true');
            return;
        }

        if (Notification.permission !== 'denied') {
            try {
                const permission = await Notification.requestPermission();
                if (!isMountedRef.current) return;
                const granted = permission === 'granted';
                setDesktopNotifEnabled(granted);
                window.localStorage.setItem(DESKTOP_NOTIF_STORAGE_KEY, String(granted));
            } catch {
                // Ignore permission prompt errors
            }
        }
    };

    useEffect(() => {
        const handleOpenChatEvent = (event) => {
            const detail = event?.detail;
            if (!detail?.id) return;
            openConversation(detail);
        };

        window.addEventListener('rmph:open-chat', handleOpenChatEvent);
        return () => window.removeEventListener('rmph:open-chat', handleOpenChatEvent);
    }, [openConversation]);

    const handleSend = async (event) => {
        if (event) event.preventDefault();
        if (!activePeer?.id || sending) return;

        const trimmed = draft.trim();
        if (!trimmed) return;

        setSending(true);
        setErrorMessage('');
        try {
            const { data } = await window.axios.post(route('chat.messages.store'), {
                recipient_id: activePeer.id,
                body: trimmed,
            });
            if (!isMountedRef.current) return;

            if (data?.message) {
                setMessages((prev) => [...prev, data.message]);
                lastMessageIdRef.current = data.message.id;
            }
            setDraft('');
            requestAnimationFrame(() => {
                scrollToBottom();
                inputRef.current?.focus();
            });
            fetchSummary();
        } catch (err) {
            if (!isMountedRef.current) return;
            setErrorMessage(err?.response?.data?.message || 'Failed to send message.');
        } finally {
            if (isMountedRef.current) {
                setSending(false);
            }
        }
    };

    const handleInputKeyDown = (event) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            handleSend();
        }
    };

    const filteredOnlineUsers = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        if (!query) return onlineUsers;
        return onlineUsers.filter(
            (user) =>
                user.name.toLowerCase().includes(query) ||
                (user.department || '').toLowerCase().includes(query),
        );
    }, [onlineUsers, searchQuery]);

    const filteredOfflineContacts = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        if (!query) return recentOfflineContacts;
        return recentOfflineContacts.filter(
            (user) =>
                user.name.toLowerCase().includes(query) ||
                (user.department || '').toLowerCase().includes(query),
        );
    }, [recentOfflineContacts, searchQuery]);

    if (!currentUser) return null;

    return (
        <div
            className="fixed bottom-4 right-4 z-40 print:hidden flex flex-col items-end gap-2"
            onKeyDown={(event) => {
                if (event.key === 'Escape' && isOpen) {
                    event.stopPropagation();
                    setIsOpen(false);
                }
            }}
        >
            {incomingToast && (
                <div
                    role="status"
                    className="w-[300px] sm:w-[340px] bg-white border border-teal-500/60 rounded-xl shadow-xl p-3 flex items-start gap-2.5"
                >
                    <button
                        type="button"
                        onClick={() => openConversation(incomingToast.peer)}
                        className="flex-1 min-w-0 text-left flex items-start gap-2.5"
                    >
                        <div className="w-8 h-8 rounded-full bg-teal-100 text-teal-800 border border-teal-300 flex items-center justify-center font-bold text-xs shrink-0">
                            {getInitials(incomingToast.peer.name)}
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center justify-between gap-1.5">
                                <span className="text-xs font-bold text-slate-900 truncate">
                                    {incomingToast.peer.name}
                                </span>
                                <span className="text-[10px] font-bold text-teal-700 shrink-0">
                                    New chat
                                </span>
                            </div>
                            <p className="text-[11px] text-slate-500 truncate">
                                {incomingToast.peer.department}
                            </p>
                            <p className="text-xs text-slate-700 truncate mt-0.5 font-medium">
                                {incomingToast.preview}
                            </p>
                        </div>
                    </button>
                    <button
                        type="button"
                        onClick={dismissToast}
                        aria-label="Dismiss notification"
                        className="p-0.5 text-slate-400 hover:text-slate-600 rounded shrink-0"
                    >
                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            )}

            {isOpen ? (
                <section
                    aria-label="Staff Chat"
                    className="w-[340px] sm:w-[380px] h-[480px] max-h-[calc(100vh-5rem)] bg-white border border-slate-200 rounded-2xl shadow-2xl flex flex-col overflow-hidden"
                >
                    {/* Header */}
                    <div className="bg-[#0f172a] border-b-2 border-teal-500 text-white px-4 py-3 flex items-center justify-between gap-2 shrink-0">
                        {activePeer ? (
                            <div className="flex items-center gap-2.5 min-w-0">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setActivePeer(null);
                                        setMessages([]);
                                        setErrorMessage('');
                                    }}
                                    aria-label="Back to online staff"
                                    className="p-1 rounded-md text-slate-300 hover:text-white hover:bg-slate-800 transition-colors shrink-0"
                                >
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M15 19l-7-7 7-7" />
                                    </svg>
                                </button>
                                <div className="min-w-0">
                                    <div className="flex items-center gap-1.5">
                                        <span
                                            className={`w-2 h-2 rounded-full shrink-0 ${activePeer.is_online ? 'bg-emerald-400' : 'bg-slate-400'}`}
                                            aria-hidden="true"
                                        />
                                        <span className="text-sm font-bold truncate">{activePeer.name}</span>
                                    </div>
                                    <p className="text-[11px] text-slate-300 truncate">
                                        {activePeer.department} · {activePeer.is_online ? 'Online now' : activePeer.last_seen_human}
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <div className="flex items-center gap-2 min-w-0">
                                <span className="w-2.5 h-2.5 rounded-full bg-emerald-400 shrink-0" aria-hidden="true" />
                                <h2 className="text-sm font-bold tracking-tight truncate">Staff Chat</h2>
                                <span className="bg-slate-800 border border-slate-700 text-emerald-300 text-[11px] font-bold px-2 py-0.5 rounded-full tabular-nums">
                                    {onlineUsers.length} online
                                </span>
                            </div>
                        )}

                        <div className="flex items-center gap-1 shrink-0">
                            <button
                                type="button"
                                onClick={toggleSound}
                                title={soundEnabled ? 'Mute chat sound' : 'Unmute chat sound'}
                                aria-label={soundEnabled ? 'Mute chat sound' : 'Unmute chat sound'}
                                className={`p-1 rounded-md transition-colors ${
                                    soundEnabled
                                        ? 'text-teal-400 hover:text-teal-300 hover:bg-slate-800'
                                        : 'text-slate-500 hover:text-slate-300 hover:bg-slate-800'
                                }`}
                            >
                                {soundEnabled ? (
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15.536 8.464a5 5 0 010 7.072M18.364 5.636a9 9 0 010 12.728M11 5L6 9H2v6h4l5 4V5z" />
                                    </svg>
                                ) : (
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15zM17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2" />
                                    </svg>
                                )}
                            </button>

                            {typeof Notification !== 'undefined' && (
                                <button
                                    type="button"
                                    onClick={toggleDesktopNotif}
                                    title={
                                        Notification.permission === 'denied'
                                            ? 'Desktop alerts blocked in browser settings'
                                            : desktopNotifEnabled
                                              ? 'Disable desktop alerts'
                                              : 'Enable desktop alerts'
                                    }
                                    aria-label={
                                        desktopNotifEnabled
                                            ? 'Disable desktop alerts'
                                            : 'Enable desktop alerts'
                                    }
                                    className={`p-1 rounded-md transition-colors ${
                                        desktopNotifEnabled
                                            ? 'text-emerald-400 hover:text-emerald-300 hover:bg-slate-800'
                                            : 'text-slate-400 hover:text-white hover:bg-slate-800'
                                    }`}
                                >
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                                    </svg>
                                </button>
                            )}

                            <button
                                type="button"
                                onClick={() => setIsOpen(false)}
                                aria-label="Minimize chat"
                                className="p-1 rounded-md text-slate-300 hover:text-white hover:bg-slate-800 transition-colors"
                            >
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    {!activePeer ? (
                        <>
                            {/* Search Bar */}
                            <div className="p-3 border-b border-slate-200 bg-slate-50 shrink-0">
                                <input
                                    type="search"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Search online staff or department..."
                                    aria-label="Search online staff"
                                    className="w-full rounded-lg border-slate-300 text-xs font-medium bg-white focus:border-teal-500 focus:ring-teal-500"
                                />
                            </div>

                            {/* Contact List */}
                            <div className="flex-1 overflow-y-auto divide-y divide-slate-100">
                                <div className="px-3.5 py-2 bg-slate-50/70 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                    Online Now ({filteredOnlineUsers.length})
                                </div>

                                {filteredOnlineUsers.length === 0 ? (
                                    <div className="px-4 py-8 text-center text-xs text-slate-500">
                                        {searchQuery.trim()
                                            ? 'No online staff match your search.'
                                            : 'No other staff are online right now.'}
                                    </div>
                                ) : (
                                    filteredOnlineUsers.map((user) => (
                                        <ContactRow
                                            key={user.id}
                                            user={user}
                                            onSelect={openConversation}
                                        />
                                    ))
                                )}

                                {filteredOfflineContacts.length > 0 && (
                                    <>
                                        <div className="px-3.5 py-2 bg-slate-50/70 text-[11px] font-bold uppercase tracking-wider text-slate-500 border-t border-slate-200">
                                            Recent Offline Chats ({filteredOfflineContacts.length})
                                        </div>
                                        {filteredOfflineContacts.map((user) => (
                                            <ContactRow
                                                key={user.id}
                                                user={user}
                                                onSelect={openConversation}
                                            />
                                        ))}
                                    </>
                                )}
                            </div>
                        </>
                    ) : (
                        <>
                            {/* Messages Area */}
                            <div
                                ref={messagesContainerRef}
                                className="flex-1 overflow-y-auto p-3.5 space-y-2.5 bg-slate-50"
                            >
                                {loadingMessages ? (
                                    <div className="py-12 text-center text-xs font-medium text-slate-500">
                                        Loading messages...
                                    </div>
                                ) : messages.length === 0 ? (
                                    <div className="py-12 text-center text-xs text-slate-500">
                                        No messages yet. Say hello to {activePeer.name}.
                                    </div>
                                ) : (
                                    messages.map((msg, idx) => {
                                        const isMine = msg.sender_id === currentUser.id;
                                        const isLatestMine =
                                            isMine && idx === messages.length - 1;
                                        return (
                                            <div
                                                key={msg.id}
                                                className={`flex flex-col ${isMine ? 'items-end' : 'items-start'}`}
                                            >
                                                <div
                                                    className={`max-w-[82%] rounded-xl px-3 py-2 text-xs leading-relaxed whitespace-pre-wrap break-words shadow-sm ${
                                                        isMine
                                                            ? 'bg-teal-600 text-white rounded-br-sm'
                                                            : 'bg-white text-slate-800 border border-slate-200 rounded-bl-sm'
                                                    }`}
                                                >
                                                    {msg.body}
                                                </div>
                                                <span className="text-[10px] text-slate-400 mt-0.5 px-1 tabular-nums">
                                                    {msg.date_label} {msg.time_label}
                                                    {isLatestMine && msg.read_at ? ' · Seen' : ''}
                                                </span>
                                            </div>
                                        );
                                    })
                                )}
                            </div>

                            {errorMessage && (
                                <div className="px-3 py-1.5 bg-rose-50 border-t border-rose-200 text-[11px] font-semibold text-rose-700">
                                    {errorMessage}
                                </div>
                            )}

                            {/* Message Composer */}
                            <form
                                onSubmit={handleSend}
                                className="p-2.5 border-t border-slate-200 bg-white flex items-end gap-2 shrink-0"
                            >
                                <textarea
                                    ref={inputRef}
                                    rows={1}
                                    value={draft}
                                    onChange={(e) => setDraft(e.target.value)}
                                    onKeyDown={handleInputKeyDown}
                                    maxLength={2000}
                                    placeholder="Type a message..."
                                    aria-label="Message input"
                                    className="flex-1 resize-none rounded-lg border-slate-300 text-xs focus:border-teal-500 focus:ring-teal-500 max-h-24"
                                />
                                <button
                                    type="submit"
                                    disabled={sending || !draft.trim()}
                                    className="px-3 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 disabled:opacity-50 text-white text-xs font-bold transition-colors shrink-0"
                                >
                                    {sending ? '...' : 'Send'}
                                </button>
                            </form>
                        </>
                    )}
                </section>
            ) : (
                <button
                    type="button"
                    onClick={() => {
                        setIsOpen(true);
                        dismissToast();
                    }}
                    className="inline-flex items-center gap-2.5 rounded-full bg-[#0f172a] hover:bg-slate-800 text-white px-4 py-2.5 shadow-xl border border-slate-700 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400"
                >
                    <span className="w-2 h-2 rounded-full bg-emerald-400 shrink-0" aria-hidden="true" />
                    <svg className="w-4 h-4 text-teal-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                    </svg>
                    <span className="text-xs font-bold tracking-wide">Staff Chat</span>
                    <span className="text-[11px] font-semibold text-slate-300 tabular-nums">
                        ({onlineUsers.length} online)
                    </span>
                    {totalUnread > 0 && (
                        <span className="bg-rose-600 text-white text-[11px] font-extrabold px-1.5 py-0.5 rounded-full leading-none tabular-nums">
                            {totalUnread > 99 ? '99+' : totalUnread}
                        </span>
                    )}
                </button>
            )}
        </div>
    );
}

function ContactRow({ user, onSelect }) {
    return (
        <button
            type="button"
            onClick={() => onSelect(user)}
            className="w-full px-3.5 py-2.5 flex items-center justify-between gap-2.5 hover:bg-teal-50/60 transition-colors text-left"
        >
            <div className="flex items-center gap-2.5 min-w-0">
                <div className="relative shrink-0">
                    <div
                        className={`w-9 h-9 rounded-full flex items-center justify-center font-bold text-xs ${
                            user.is_online
                                ? 'bg-emerald-100 text-emerald-800 border border-emerald-300'
                                : 'bg-slate-100 text-slate-600 border border-slate-200'
                        }`}
                    >
                        {getInitials(user.name)}
                    </div>
                    <span
                        className={`absolute bottom-0 right-0 w-2.5 h-2.5 rounded-full border-2 border-white ${
                            user.is_online ? 'bg-emerald-500' : 'bg-slate-300'
                        }`}
                        aria-hidden="true"
                    />
                </div>
                <div className="min-w-0">
                    <div className="flex items-center gap-1.5">
                        <span className="text-xs font-bold text-slate-800 truncate">{user.name}</span>
                    </div>
                    <div className="text-[11px] text-slate-500 font-medium truncate">
                        {user.department}
                    </div>
                    {user.last_message && (
                        <div className="text-[11px] text-slate-500 truncate mt-0.5">
                            {user.last_message_is_mine ? 'You: ' : ''}
                            {user.last_message}
                        </div>
                    )}
                </div>
            </div>

            <div className="flex flex-col items-end gap-1 shrink-0">
                {user.last_message_time && (
                    <span className="text-[10px] text-slate-400 tabular-nums">
                        {user.last_message_time}
                    </span>
                )}
                {user.unread_count > 0 && (
                    <span className="bg-rose-600 text-white text-[10px] font-extrabold px-1.5 py-0.5 rounded-full leading-none tabular-nums">
                        {user.unread_count}
                    </span>
                )}
            </div>
        </button>
    );
}
