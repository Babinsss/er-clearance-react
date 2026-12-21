import {
    Dialog,
    DialogPanel,
    Transition,
    TransitionChild,
} from '@headlessui/react';

export default function Modal({
    children,
    show = false,
    maxWidth = '2xl',
    closeable = true,
    onClose = () => {},
    zIndexClass = 'z-50',
    panelClassName = '',
}) {
    const close = () => {
        if (closeable) {
            onClose();
        }
    };

    const maxWidthClass = {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
        '3xl': 'sm:max-w-3xl',
        '4xl': 'sm:max-w-4xl',
        '5xl': 'sm:max-w-5xl',
        '6xl': 'sm:max-w-6xl',
        '7xl': 'sm:max-w-7xl',
    }[maxWidth] || 'sm:max-w-2xl';

    return (
        <Transition show={show} leave="duration-200 motion-reduce:duration-150">
            <Dialog
                as="div"
                className={`fixed inset-0 ${zIndexClass} flex transform items-center justify-center overflow-y-auto px-4 py-6 transition-all motion-reduce:transition-none`}
                onClose={close}
            >
                <TransitionChild
                    enter="ease-out duration-300 motion-reduce:duration-150"
                    enterFrom="opacity-0"
                    enterTo="opacity-100"
                    leave="ease-in duration-200 motion-reduce:duration-150"
                    leaveFrom="opacity-100"
                    leaveTo="opacity-0"
                >
                    <div className="fixed inset-0 bg-slate-900/60 backdrop-blur-sm" />
                </TransitionChild>

                <TransitionChild
                    enter="ease-out duration-300 motion-reduce:duration-150"
                    enterFrom="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95 motion-reduce:translate-y-0 motion-reduce:scale-100"
                    enterTo="opacity-100 translate-y-0 sm:scale-100"
                    leave="ease-in duration-200 motion-reduce:duration-150"
                    leaveFrom="opacity-100 translate-y-0 sm:scale-100"
                    leaveTo="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95 motion-reduce:translate-y-0 motion-reduce:scale-100"
                >
                    <DialogPanel
                        className={`relative my-auto w-full transform overflow-hidden rounded-xl bg-white shadow-2xl transition-all motion-reduce:transition-none motion-reduce:transform-none sm:mx-auto ${maxWidthClass} ${panelClassName}`}
                    >
                        {children}
                    </DialogPanel>
                </TransitionChild>
            </Dialog>
        </Transition>
    );
}
