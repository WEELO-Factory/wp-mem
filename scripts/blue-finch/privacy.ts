import { siteHost } from './credentials.ts';

export function safeText(value: string) {
    if (value.toLowerCase().includes(siteHost)) return false;
    return !/[\p{Cc}\p{Cf}<>@]|:\/\/|www\.|notion\.com|wordpress\.com\/|(?:nonce|token|password|secret|cookie)\s*[:=]|\bBearer\s|(?:gh[pousr]_|github_pat_|sk-)[\w-]{8,}|[\w-]{40,}/iu.test(value);
}
