import { useCallback, useEffect, useId, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { dragHandle } from '@wordpress/icons';
import {
    DRAG_START_DISTANCE_PX,
    LONG_PRESS_DELAY_MS,
    LONG_PRESS_MOVE_TOLERANCE_PX,
    reorderSection,
    resolveDropPlacement,
    shouldIgnoreLongPressTarget,
    stepSection,
} from './section-order.mjs';

function announce(message) {
    const speak =
        /** @type {{ wp?: { a11y?: { speak?: (text: string, ariaLive?: string) => void } } }} */ (window)
            ?.wp?.a11y?.speak;
    if (typeof speak === 'function') speak(message, 'polite');
}

function vibrateLight() {
    try {
        if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
            navigator.vibrate(10);
        }
    } catch {}
}

export function useSectionReorder({
    surface,
    order,
    visibleIds,
    onCommit,
    containerRef,
    scrollContainerSelector,
    disabled = false,
}) {
    const hintId = useId();
    const [draggingId, setDraggingId] = useState(/** @type {string | null} */ (null));
    const [dropTarget, setDropTarget] = useState(
        /** @type {{ targetId: string, position: 'before' | 'after' } | null} */ (null)
    );
    const [keyboardGrab, setKeyboardGrab] = useState(
        /** @type {{ sectionId: string, initialOrder: string[], previewOrder: string[] } | null} */ (null)
    );

    const orderRef = useRef(order);
    const visibleIdsRef = useRef(visibleIds);
    const onCommitRef = useRef(onCommit);
    const isDraggingRef = useRef(false);
    const lastDragEndRef = useRef(0);
    const refocusingRef = useRef(false);
    const sessionRef = useRef(
        /** @type {{
         *   sectionId: string,
         *   label: string,
         *   pointerId: number | null,
         *   startX: number,
         *   startY: number,
         *   currentY: number,
         *   isTouch: boolean,
         *   activated: boolean,
         *   finished: boolean,
         *   timerId: number | null,
         *   dropTarget: { targetId: string, position: 'before' | 'after' } | null,
         *   detach: (() => void) | null
         * } | null} */ (null)
    );
    const suppressClickTimerRef = useRef(/** @type {number | null} */ (null));
    const suppressClickListenerRef = useRef(/** @type {((event: Event) => void) | null} */ (null));
    const autoScrollFrameRef = useRef(/** @type {number | null} */ (null));

    orderRef.current = order;
    visibleIdsRef.current = visibleIds;
    onCommitRef.current = onCommit;

    const clearSuppressClick = useCallback(() => {
        if (suppressClickTimerRef.current !== null) {
            window.clearTimeout(suppressClickTimerRef.current);
            suppressClickTimerRef.current = null;
        }
        if (suppressClickListenerRef.current) {
            window.removeEventListener('click', suppressClickListenerRef.current, true);
            suppressClickListenerRef.current = null;
        }
    }, []);

    const armSuppressClick = useCallback(() => {
        clearSuppressClick();
        const block = (event) => {
            const root = containerRef.current;
            if (!root || !(event.target instanceof Node) || !root.contains(event.target)) {
                clearSuppressClick();
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            clearSuppressClick();
        };
        suppressClickListenerRef.current = block;
        window.addEventListener('click', block, true);
        suppressClickTimerRef.current = window.setTimeout(clearSuppressClick, 300);
    }, [clearSuppressClick, containerRef]);

    const stopAutoScroll = useCallback(() => {
        if (autoScrollFrameRef.current !== null) {
            cancelAnimationFrame(autoScrollFrameRef.current);
            autoScrollFrameRef.current = null;
        }
    }, []);

    const measureSections = useCallback(() => {
        const root = containerRef.current;
        if (!root) return [];
        return Array.from(root.querySelectorAll('[data-wm-section]'))
            .map((node) => {
                const id = node.getAttribute('data-wm-section');
                const rect = node.getBoundingClientRect();
                return id ? { id, top: rect.top, bottom: rect.bottom } : null;
            })
            .filter(Boolean);
    }, [containerRef]);

    const getScrollContainer = useCallback(() => {
        const root = containerRef.current;
        if (!root || !scrollContainerSelector) return null;
        return root.closest(scrollContainerSelector);
    }, [containerRef, scrollContainerSelector]);

    const cleanupSession = useCallback(
        (commit) => {
            const session = sessionRef.current;
            if (!session || session.finished) return;
            session.finished = true;
            sessionRef.current = null;

            if (session.timerId !== null) {
                window.clearTimeout(session.timerId);
            }
            stopAutoScroll();
            session.detach?.();

            const wasActivated = session.activated;
            const target = session.dropTarget;
            const sourceId = session.sectionId;

            isDraggingRef.current = false;
            if (wasActivated) lastDragEndRef.current = Date.now();
            setDraggingId(null);
            setDropTarget(null);

            if (wasActivated) {
                armSuppressClick();
                if (commit && target) {
                    const nextOrder = reorderSection(orderRef.current, sourceId, target.targetId, target.position);
                    if (nextOrder !== orderRef.current) {
                        onCommitRef.current(nextOrder);
                        announce(`Moved ${session.label} section.`);
                    }
                }
            }
        },
        [armSuppressClick, stopAutoScroll]
    );

    useEffect(() => {
        return () => {
            cleanupSession(false);
            clearSuppressClick();
        };
    }, [cleanupSession, clearSuppressClick]);

    const startPointerSession = useCallback(
        ({ sectionId, label, pointerId, startX, startY, isTouch }) => {
            cleanupSession(false);
            if (disabled || visibleIdsRef.current.length < 2) return;

            const scrollEl = getScrollContainer();
            const startScrollTop = scrollEl ? scrollEl.scrollTop : 0;
            const startScrollLeft = scrollEl ? scrollEl.scrollLeft : 0;
            const session = {
                sectionId,
                label,
                pointerId,
                startX,
                startY,
                currentY: startY,
                isTouch,
                activated: false,
                finished: false,
                timerId: /** @type {number | null} */ (null),
                dropTarget: /** @type {{ targetId: string, position: 'before' | 'after' } | null} */ (null),
                detach: null,
            };
            sessionRef.current = session;

            const updatePlacement = (clientY) => {
                session.currentY = clientY;
                const nextTarget = resolveDropPlacement(measureSections(), sectionId, clientY);
                session.dropTarget = nextTarget;
                setDropTarget((prev) =>
                    prev?.targetId === nextTarget?.targetId && prev?.position === nextTarget?.position
                        ? prev
                        : nextTarget
                );
            };

            const tickAutoScroll = () => {
                if (session.finished || !session.activated || !scrollEl) {
                    autoScrollFrameRef.current = null;
                    return;
                }
                const rect = scrollEl.getBoundingClientRect();
                const edge = 48;
                let delta = 0;
                if (session.currentY < rect.top + edge) {
                    delta = -Math.ceil(((rect.top + edge - session.currentY) / edge) * 12);
                } else if (session.currentY > rect.bottom - edge) {
                    delta = Math.ceil(((session.currentY - (rect.bottom - edge)) / edge) * 12);
                }
                if (delta !== 0) {
                    const before = scrollEl.scrollTop;
                    scrollEl.scrollTop += delta;
                    if (scrollEl.scrollTop !== before) {
                        updatePlacement(session.currentY);
                    }
                }
                autoScrollFrameRef.current = requestAnimationFrame(tickAutoScroll);
            };

            const activate = (clientY) => {
                if (session.finished || session.activated) return;
                session.activated = true;
                isDraggingRef.current = true;
                setKeyboardGrab(null);
                setDraggingId(sectionId);
                if (isTouch) vibrateLight();
                updatePlacement(clientY);
                if (scrollEl && autoScrollFrameRef.current === null) {
                    autoScrollFrameRef.current = requestAnimationFrame(tickAutoScroll);
                }
                if (isTouch) {
                    announce(`${label} ready to move. Drag up or down and release to place.`);
                }
            };

            const onPointerMove = (event) => {
                if (session.finished) return;
                if (session.pointerId !== null && event.pointerId !== session.pointerId) return;
                const dx = event.clientX - session.startX;
                const dy = event.clientY - session.startY;
                if (!session.activated) {
                    if (isTouch) {
                        if (Math.hypot(dx, dy) > LONG_PRESS_MOVE_TOLERANCE_PX) {
                            cleanupSession(false);
                        }
                    } else if (Math.hypot(dx, dy) >= DRAG_START_DISTANCE_PX) {
                        activate(event.clientY);
                    }
                    return;
                }
                event.preventDefault();
                updatePlacement(event.clientY);
            };

            const onTouchMove = (event) => {
                if (session.finished || !isTouch) return;
                const touch = event.touches?.[0];
                if (!touch) return;
                if (!session.activated) {
                    const dx = touch.clientX - session.startX;
                    const dy = touch.clientY - session.startY;
                    if (Math.hypot(dx, dy) > LONG_PRESS_MOVE_TOLERANCE_PX) {
                        cleanupSession(false);
                    }
                    return;
                }
                event.preventDefault();
                updatePlacement(touch.clientY);
            };

            const onPointerUp = (event) => {
                if (session.finished) return;
                if (session.pointerId !== null && event.pointerId !== session.pointerId) return;
                if (session.activated) {
                    event.preventDefault();
                    updatePlacement(event.clientY);
                }
                cleanupSession(session.activated);
            };

            const onTouchEnd = (event) => {
                if (session.finished || !isTouch) return;
                const touch = event.changedTouches?.[0];
                if (session.activated) {
                    event.preventDefault();
                    if (touch) updatePlacement(touch.clientY);
                }
                cleanupSession(session.activated);
            };

            const onCancel = () => cleanupSession(false);

            const onContextMenu = (event) => {
                if (!session.finished && isTouch) {
                    event.preventDefault();
                }
            };

            const onScroll = () => {
                if (!session.finished && !session.activated && isTouch && scrollEl) {
                    if (
                        Math.abs(scrollEl.scrollTop - startScrollTop) > 4 ||
                        Math.abs(scrollEl.scrollLeft - startScrollLeft) > 4
                    ) {
                        cleanupSession(false);
                    }
                }
            };

            const onKeyDown = (event) => {
                if (!session.finished && event.key === 'Escape') {
                    event.preventDefault();
                    cleanupSession(false);
                }
            };

            window.addEventListener('pointermove', onPointerMove, { passive: false });
            window.addEventListener('pointerup', onPointerUp, { passive: false });
            window.addEventListener('pointercancel', onCancel);
            window.addEventListener('keydown', onKeyDown);
            if (isTouch) {
                window.addEventListener('touchmove', onTouchMove, { passive: false });
                window.addEventListener('touchend', onTouchEnd, { passive: false });
                window.addEventListener('touchcancel', onCancel);
                window.addEventListener('contextmenu', onContextMenu);
                scrollEl?.addEventListener('scroll', onScroll, { passive: true });
                session.timerId = window.setTimeout(() => activate(session.currentY), LONG_PRESS_DELAY_MS);
            }

            session.detach = () => {
                window.removeEventListener('pointermove', onPointerMove);
                window.removeEventListener('pointerup', onPointerUp);
                window.removeEventListener('pointercancel', onCancel);
                window.removeEventListener('keydown', onKeyDown);
                if (isTouch) {
                    window.removeEventListener('touchmove', onTouchMove);
                    window.removeEventListener('touchend', onTouchEnd);
                    window.removeEventListener('touchcancel', onCancel);
                    window.removeEventListener('contextmenu', onContextMenu);
                    scrollEl?.removeEventListener('scroll', onScroll);
                }
            };
        },
        [cleanupSession, disabled, getScrollContainer, measureSections]
    );

    const onHandlePointerDown = (sectionId, label, event) => {
        if (disabled || visibleIdsRef.current.length < 2) return;
        if (event.pointerType === 'touch') return;
        if (event.button !== 0) return;
        event.preventDefault();
        event.stopPropagation();
        startPointerSession({
            sectionId,
            label,
            pointerId: event.pointerId ?? null,
            startX: event.clientX,
            startY: event.clientY,
            isTouch: false,
        });
    };

    const onSectionPointerDown = (sectionId, label, event) => {
        if (disabled || visibleIdsRef.current.length < 2) return;
        if (event.pointerType !== 'touch' || event.isPrimary === false) return;
        if (shouldIgnoreLongPressTarget(event.target)) return;
        startPointerSession({
            sectionId,
            label,
            pointerId: event.pointerId ?? null,
            startX: event.clientX,
            startY: event.clientY,
            isTouch: true,
        });
    };

    const focusHandle = (sectionId) => {
        refocusingRef.current = true;
        requestAnimationFrame(() => {
            const root = containerRef.current;
            const handle = /** @type {HTMLElement | null} */ (
                root?.querySelector(`[data-wm-drag-handle="${sectionId}"]`)
            );
            handle?.focus({ preventScroll: true });
            refocusingRef.current = false;
        });
    };

    const onHandleKeyDown = (sectionId, label, event) => {
        if (disabled || visibleIdsRef.current.length < 2) return;

        if (event.key === ' ' || event.key === 'Enter') {
            event.preventDefault();
            event.stopPropagation();
            if (event.repeat) return;
            if (keyboardGrab?.sectionId === sectionId) {
                const { initialOrder, previewOrder } = keyboardGrab;
                setKeyboardGrab(null);
                if (previewOrder.some((id, idx) => id !== initialOrder[idx])) {
                    onCommitRef.current(previewOrder);
                }
                announce(`${label} dropped.`);
            } else {
                const current = orderRef.current;
                setKeyboardGrab({ sectionId, initialOrder: current, previewOrder: current });
                announce(`${label} grabbed. Use Up and Down arrow keys to move, Space or Enter to drop, Escape to cancel.`);
            }
            return;
        }

        if (event.key === 'Escape' && keyboardGrab?.sectionId === sectionId) {
            event.preventDefault();
            event.stopPropagation();
            setKeyboardGrab(null);
            announce(`Cancelled reordering ${label}.`);
            return;
        }

        const isArrow = event.key === 'ArrowUp' || event.key === 'ArrowDown';
        if (!isArrow) return;
        const direction = event.key === 'ArrowUp' ? -1 : 1;

        if (keyboardGrab?.sectionId === sectionId) {
            event.preventDefault();
            event.stopPropagation();
            const currentVisible = keyboardGrab.previewOrder.filter((id) => visibleIdsRef.current.includes(id));
            const next = stepSection(keyboardGrab.previewOrder, currentVisible, sectionId, direction);
            if (next !== keyboardGrab.previewOrder) {
                refocusingRef.current = true;
                setKeyboardGrab((prev) => (prev ? { ...prev, previewOrder: next } : null));
                focusHandle(sectionId);
                const nextIndex = next.filter((id) => currentVisible.includes(id)).indexOf(sectionId) + 1;
                announce(`Moved ${label} to position ${nextIndex} of ${currentVisible.length}.`);
            }
            return;
        }

        if (event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            event.preventDefault();
            event.stopPropagation();
            const currentVisible = orderRef.current.filter((id) => visibleIdsRef.current.includes(id));
            const next = stepSection(orderRef.current, currentVisible, sectionId, direction);
            if (next !== orderRef.current) {
                refocusingRef.current = true;
                onCommitRef.current(next);
                focusHandle(sectionId);
                const nextIndex = next.filter((id) => currentVisible.includes(id)).indexOf(sectionId) + 1;
                announce(`Moved ${label} to position ${nextIndex} of ${currentVisible.length}.`);
            }
        }
    };

    const onHandleBlur = (sectionId) => {
        if (refocusingRef.current) return;
        if (keyboardGrab?.sectionId === sectionId) {
            const { initialOrder, previewOrder } = keyboardGrab;
            setKeyboardGrab(null);
            if (previewOrder.some((id, idx) => id !== initialOrder[idx])) {
                onCommitRef.current(previewOrder);
            }
        }
    };

    const wasRecentlyDragging = useCallback(
        () => isDraggingRef.current || Date.now() - lastDragEndRef.current < 400,
        []
    );

    const activeOrder = keyboardGrab ? keyboardGrab.previewOrder : order;
    const activeDraggingId = keyboardGrab ? keyboardGrab.sectionId : draggingId;

    return {
        surface,
        hintId,
        activeOrder,
        draggingId: activeDraggingId,
        keyboardGrabbedId: keyboardGrab?.sectionId || null,
        dropTarget,
        isDraggingRef,
        wasRecentlyDragging,
        isReordering: Boolean(draggingId),
        onHandlePointerDown,
        onSectionPointerDown,
        onHandleKeyDown,
        onHandleBlur,
    };
}

export function ReorderHint({ id }) {
    return (
        <span id={id} className="screen-reader-text">
            Press Space or Enter to grab, Up or Down arrows to move, Space or Enter to drop, Escape to cancel.
        </span>
    );
}

export function DragHandle({
    sectionId,
    label,
    className = '',
    reorder,
}) {
    const grabbed = reorder.keyboardGrabbedId === sectionId;
    return (
        <Button
            className={className ? `wm-drag-handle ${className}` : 'wm-drag-handle'}
            icon={dragHandle}
            size="small"
            label={`Reorder ${label} section`}
            aria-label={`Reorder ${label} section`}
            aria-pressed={grabbed}
            aria-describedby={reorder.hintId}
            data-wm-drag-handle={sectionId}
            onPointerDown={(event) => reorder.onHandlePointerDown(sectionId, label, event)}
            onKeyDown={(event) => reorder.onHandleKeyDown(sectionId, label, event)}
            onBlur={() => reorder.onHandleBlur(sectionId)}
            onClick={(event) => event.stopPropagation()}
        />
    );
}
