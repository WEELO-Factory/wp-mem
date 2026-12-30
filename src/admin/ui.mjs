export function updateRequestData(previous, request, change) {
    const data = change(previous.data);
    return Object.is(data, previous.data) ? previous : { ...request, data };
}
