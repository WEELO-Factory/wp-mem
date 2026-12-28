/**
 * Browser bundle entrypoint for shared wp-mem helpers.
 *
 * Built into:
 * - assets/admin/helpers.js  (classic IIFE exposing window.wpMemHelpers)
 * - assets/admin/helpers.mjs (standalone ES module for WordPress script modules)
 */

export { isSupportedSpacedDateQuery } from './calendar.mjs';
export { hasOpenInteractiveOverlay, isFormInputTarget, isVisibleElement } from './dom-guards.mjs';
export { isEmbeddedEditor, postToParent } from './editor-bridge.mjs';
export { isSafeColorValue, sanitizeSafeColorStyle } from '../shared/color.mjs';
export { isSafeLinkUrl, isSafeUrl } from '../shared/url.mjs';
