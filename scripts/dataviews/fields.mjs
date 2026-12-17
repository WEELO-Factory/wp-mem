// Property IDs have their own namespace so e.g. a user-defined "title" cannot
// overwrite the record title or one of the fields used for authorization.
export const propertyId = (id) => 'property_' + id;
const fromId = (id) => id.startsWith('property_') ? id.slice(9) : id;

const operators = {
    is: 'eq', isNot: 'neq', contains: 'contains', notContains: 'not_contains',
    isAny: 'in', greaterThan: 'gt', greaterThanOrEqual: 'gte',
    lessThan: 'lt', lessThanOrEqual: 'lte', on: 'on', before: 'before',
    after: 'after', beforeInc: 'on_or_before', afterInc: 'on_or_after',
};

const byType = {
    text: ['contains', 'notContains', 'is', 'isNot'],
    number: ['is', 'isNot', 'greaterThan', 'greaterThanOrEqual', 'lessThan', 'lessThanOrEqual'],
    status: ['is', 'isNot', 'isAny'],
    person: ['is', 'isNot'],
    date: ['on', 'before', 'after', 'beforeInc', 'afterInc'],
    boolean: ['is', 'isNot'],
};

export function describeProperty(property, people = []) {
    const { id, name, type, options = [] } = property;
    const field = {
        id: propertyId(id),
        label: name,
        type: ({ tags: 'array', relation: 'array', status: 'text', person: 'integer' })[type] || type,
        enableSorting: !['tags', 'relation'].includes(type),
        enableGlobalSearch: type === 'text',
        filterBy: byType[type] ? { operators: byType[type] } : false,
    };
    if (type === 'status' || type === 'tags') {
        field.elements = options.map((value) => ({ label: value, value }));
    }
    if (type === 'person') field.elements = people.map(({ id, name }) => ({ label: name, value: id }));
    return field;
}

export function asItem(record, schema) {
    const item = { id: record.id, title: record.title, record };
    for (const field of schema) {
        item[propertyId(field.id)] = Object.hasOwn(record.fields, field.id)
            ? record.fields[field.id] : field.default;
    }
    return item;
}

export function changedProperties(changes, schema) {
    return Object.fromEntries(schema.filter(({ id }) => Object.hasOwn(changes, propertyId(id)))
        .map(({ id }) => [id, changes[propertyId(id)]]));
}

export function viewQuery(view) {
    const filters = (view.filters || [])
        .filter((rule) => rule.operator in operators && rule.value != null && rule.value !== '')
        .map(({ field, operator, value }) => ({ field: fromId(field), op: operators[operator], value }));
    return {
        filters,
        sort: view.sort?.field ? [{ field: fromId(view.sort.field), direction: view.sort.direction }] : [],
        search: view.search || '',
        page: view.page || 1,
        perPage: Math.min(100, Math.max(1, view.perPage || 25)),
    };
}
