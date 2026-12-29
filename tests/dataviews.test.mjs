import test from 'node:test';
import assert from 'node:assert/strict';
import {
    asItem,
    changedProperties,
    describeFormFields,
    describeProperty,
    formFieldsSignature,
    formatGroupLabel,
    formatPropertyLabel,
    normalizeBooleanOperand,
    normalizeClearedPropertyValue,
    normalizeTagTokens,
    tagTokens,
    validateRecordValues,
    validateTagsValue,
    viewQuery,
} from '../scripts/dataviews/fields.mjs';
import {
    canModifyPreset,
    chooseLayout,
    compatiblePresetFilters,
    formatFilterSummary,
    mergePrimarySort,
    normalizeFilterRule,
    presetVisibilityOptions,
    updateSortRule,
    viewVisibilityOptions,
} from '../src/admin/databases.mjs';

test('#41 DataForm keeps property IDs separate from the page title and record ID', () => {
    const schema = [{ id: 'id' }, { id: 'title' }, { id: 'done', default: true }, { id: 'cost' }];
    const item = asItem({ id: 8, title: 'Page', fields: { id: 12, title: 'Task', done: false, cost: 0 } }, schema);
    assert.equal(item.id, 8);
    assert.equal(item.title, 'Page');
    assert.equal(item.property_id, 12);
    assert.equal(item.property_title, 'Task');
    assert.equal(item.property_done, false);
    assert.equal(item.property_cost, 0);
    assert.deepEqual(changedProperties({ id: 2, property_title: 'New', property_done: false }, schema),
        { title: 'New', done: false });
});

test('#41 tag validation flags unlisted tags with allowed choices, marks error tokens, and clears on correction', () => {
    const allowed = ['Design', 'Engineering', 'Docs', 'Urgent'];

    assert.deepEqual(
        normalizeTagTokens([{ value: ' Docs ' }, 'Engineering', 'Docs', '   ', { value: 'UnsupportedTag' }]),
        ['Docs', 'Engineering', 'UnsupportedTag'],
    );

    const invalid = validateTagsValue(['Docs', 'UnsupportedTag'], allowed);
    assert.equal(invalid.valid, false);
    assert.deepEqual(invalid.invalid, ['UnsupportedTag']);
    assert.match(invalid.message, /UnsupportedTag/);
    assert.match(invalid.message, /Design, Engineering, Docs, Urgent/);
    assert.match(invalid.message, /unlisted|not allowed|choose/i);

    const tokens = tagTokens(['Docs', 'UnsupportedTag'], allowed);
    assert.equal(tokens.length, 2);
    assert.deepEqual(tokens[0], { value: 'Docs' });
    assert.equal(tokens[1].value, 'UnsupportedTag');
    assert.equal(tokens[1].status, 'error');
    assert.match(tokens[1].title, /UnsupportedTag/);

    const multiInvalid = validateTagsValue(['Docs', 'BadOne', 'BadTwo'], allowed);
    assert.equal(multiInvalid.valid, false);
    assert.deepEqual(multiInvalid.invalid, ['BadOne', 'BadTwo']);
    assert.match(multiInvalid.message, /BadOne/);
    assert.match(multiInvalid.message, /BadTwo/);

    const corrected = validateTagsValue(['Docs', 'Engineering'], allowed);
    assert.deepEqual(corrected, { valid: true, invalid: [], message: '' });
    assert.deepEqual(tagTokens(['Docs', 'Engineering'], allowed), [{ value: 'Docs' }, { value: 'Engineering' }]);

    assert.deepEqual(validateTagsValue([], allowed), { valid: true, invalid: [], message: '' }, 'Clearing tags or using free-form tags (when no options are constrained) is valid.');
    assert.deepEqual(validateTagsValue(['Anything'], []), { valid: true, invalid: [], message: '' });
});

test('#41 record field validation checks all six typed properties and blocks invalid saves', () => {
    const schema = [
        { id: 'status', name: 'Status', type: 'status', options: ['To do', 'In progress', 'Review', 'Done'] },
        { id: 'tags', name: 'Tags', type: 'tags', options: ['Design', 'Engineering', 'Docs', 'Urgent'] },
        { id: 'priority', name: 'Priority', type: 'number', options: [] },
        { id: 'notes', name: 'Notes', type: 'text', options: [] },
        { id: 'owner', name: 'Owner', type: 'person', options: [] },
        { id: 'due_date', name: 'Due date', type: 'date', options: [] },
    ];

    const valid = {
        status: 'To do',
        tags: ['Docs'],
        priority: 3,
        notes: 'Scope',
        owner: '2',
        due_date: '2028-02-29',
    };
    assert.deepEqual(validateRecordValues(schema, valid), { valid: true, errors: {} });
    assert.deepEqual(
        validateRecordValues(schema, { status: '', tags: [], priority: null, notes: '', owner: '', due_date: '' }),
        { valid: true, errors: {} },
    );

    for (const [key, badValue] of Object.entries({
        status: 'Unlisted',
        tags: ['UnsupportedTag'],
        priority: Number.NaN,
        notes: { x: 'test' },
        owner: 'not-a-person',
        due_date: '2027-02-29',
    })) {
        const result = validateRecordValues(schema, { ...valid, [key]: badValue });
        assert.equal(result.valid, false, `Expected ${key} to fail validation`);
        assert.ok(result.errors[key], `Expected an error message for ${key}`);
    }
});

test('#49 Gallery maps to the native grid without requiring a date or status', () => {
    assert.equal(chooseLayout({ layout: 'gallery' }), 'grid');
    assert.equal(chooseLayout({ layout: 'grid', types: ['text'] }), 'grid');
});

test('#49 Group labels format person display names, relations, booleans, zero, and unassigned values', () => {
    const people = [
        { id: 1, name: 'Maya Chen' },
        { id: 2, name: 'Leo Patel' },
    ];
    const ownerField = { id: 'owner', name: 'Owner', type: 'person' };
    const projectField = { id: 'project', name: 'Project', type: 'relation' };
    const approvedField = { id: 'approved', name: 'Approved', type: 'boolean' };
    const priorityField = { id: 'priority', name: 'Priority', type: 'number' };

    assert.equal(formatGroupLabel({ fields: { owner: 1 } }, ownerField, people), 'Maya Chen');
    assert.equal(formatGroupLabel({ fields: { owner: '2' } }, ownerField, people), 'Leo Patel');
    assert.equal(formatGroupLabel({ fields: { owner: 99 } }, ownerField, people), 'User #99');
    assert.equal(formatGroupLabel({ fields: { owner: null } }, ownerField, people), 'Unassigned');
    assert.equal(formatPropertyLabel({ fields: { owner: null } }, ownerField, people), '');
    assert.equal(
        formatGroupLabel(
            { fields: { project: [10] }, resolvedRelations: { project: [{ id: 10, title: 'Sailing' }] } },
            projectField,
            people,
        ),
        'Sailing',
    );
    assert.equal(
        formatGroupLabel({ fields: { project: [] }, resolvedRelations: { project: [] } }, projectField, people),
        'Unassigned',
    );
    assert.equal(formatGroupLabel({ fields: { approved: true } }, approvedField, people), 'Yes');
    assert.equal(formatGroupLabel({ fields: { approved: false } }, approvedField, people), 'No');
    assert.equal(formatGroupLabel({ fields: { approved: null } }, approvedField, people), 'Unassigned');
    assert.equal(formatGroupLabel({ fields: { priority: 0 } }, priorityField, people), '0');
});

test('#49 Multi-sort editing and direction changes preserve unchanged rules and ownership gates visibility', () => {
    const initial = [
        { field: 'status', direction: 'asc' },
        { field: 'priority', direction: 'desc' },
    ];
    const flipped = updateSortRule(initial, 0, { direction: 'desc' });
    assert.deepEqual(flipped, [
        { field: 'status', direction: 'desc' },
        { field: 'priority', direction: 'desc' },
    ]);
    assert.deepEqual(updateSortRule(flipped, 1, { direction: 'asc' }), [
        { field: 'status', direction: 'desc' },
        { field: 'priority', direction: 'asc' },
    ]);
    assert.deepEqual(updateSortRule(flipped, 1, { field: '' }), [{ field: 'status', direction: 'desc' }]);
    assert.deepEqual(updateSortRule(flipped, 0, { field: '' }), [{ field: 'priority', direction: 'desc' }]);
    assert.deepEqual(updateSortRule([], 0, { field: 'priority' }), [{ field: 'priority', direction: 'asc' }]);

    assert.deepEqual(mergePrimarySort(initial, [{ field: 'status', direction: 'desc' }]), [
        { field: 'status', direction: 'desc' },
        { field: 'priority', direction: 'desc' },
    ], 'Flipping primary sort direction in DataViews preserves secondary tie-breaker rules.');
    assert.deepEqual(mergePrimarySort(initial, [{ field: 'title', direction: 'asc' }]), [
        { field: 'title', direction: 'asc' },
    ]);

    const sharedViews = [
        { id: 'v1', visibility: 'shared', ownerId: 1 },
        { id: 'v2', visibility: 'shared', ownerId: 1 },
    ];
    const ownerVis = viewVisibilityOptions({
        creating: false,
        canEditDb: true,
        saved: sharedViews[0],
        views: sharedViews,
        currentUserId: 1,
    });
    assert.equal(ownerVis.canChoosePrivate, true);
    assert.equal(ownerVis.disabled, false);

    const teammateVis = viewVisibilityOptions({
        creating: false,
        canEditDb: true,
        saved: sharedViews[0],
        views: sharedViews,
        currentUserId: 2,
    });
    assert.equal(teammateVis.canChooseShared, true);
    assert.equal(teammateVis.canChoosePrivate, false);
    assert.equal(teammateVis.disabled, true);
    assert.match(teammateVis.help, /owner/i);

    const lastSharedVis = viewVisibilityOptions({
        creating: false,
        canEditDb: true,
        saved: sharedViews[0],
        views: [sharedViews[0]],
        currentUserId: 1,
    });
    assert.equal(lastSharedVis.canChoosePrivate, false);
    assert.equal(lastSharedVis.disabled, true);

    const readerPrivateVis = viewVisibilityOptions({
        creating: false,
        canEditDb: false,
        saved: { id: 'vp', visibility: 'private', ownerId: 3 },
        views: [sharedViews[0], { id: 'vp', visibility: 'private', ownerId: 3 }],
        currentUserId: 3,
    });
    assert.equal(readerPrivateVis.canChooseShared, false);
    assert.equal(readerPrivateVis.canChoosePrivate, true);
    assert.equal(readerPrivateVis.disabled, true);
});

test('#50 DataViews only offers operators supported by each database property', () => {
    const people = [{ id: 3, name: 'Owner' }];
    const person = describeProperty({ id: 'assignee', name: 'Assignee', type: 'person' }, people);
    assert.deepEqual(person.elements, [{ label: 'Owner', value: 3 }]);
    const personFilter = person.filterBy;
    assert.ok(personFilter && typeof personFilter === 'object');
    assert.deepEqual(personFilter.operators, ['is', 'isNot']);
    const status = describeProperty({ id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'] });
    const statusFilter = status.filterBy;
    assert.ok(statusFilter && typeof statusFilter === 'object');
    assert.deepEqual(statusFilter.operators, ['isAny', 'isNone']);
    const date = describeProperty({ id: 'due', type: 'date' });
    const dateFilter = date.filterBy;
    assert.ok(dateFilter && typeof dateFilter === 'object');
    assert.ok(dateFilter.operators.includes('beforeInc'));
    assert.equal(describeProperty({ id: 'link', type: 'relation' }).filterBy, false);
});

test('#50 Normalizes stored boolean operands, multi-status selections, and formats saved filter summaries safely', () => {
    assert.equal(normalizeBooleanOperand(true), true);
    assert.equal(normalizeBooleanOperand('true'), true);
    assert.equal(normalizeBooleanOperand('1'), true);
    assert.equal(normalizeBooleanOperand(false), false);
    assert.equal(normalizeBooleanOperand('false'), false);
    assert.equal(normalizeBooleanOperand('0'), false);
    assert.equal(normalizeBooleanOperand(''), false);

    const schema = [
        { id: 'approved', name: 'Approved', type: 'boolean' },
        { id: 'status', name: 'Status', type: 'status', options: ['To do', 'In progress', 'Done'] },
        { id: 'owner', name: 'Owner', type: 'person' },
        { id: 'project', name: 'Project', type: 'relation', targetDb: 5 },
    ];
    assert.deepEqual(normalizeFilterRule({ field: 'approved', op: 'eq', value: 'false' }, schema), {
        field: 'approved',
        op: 'eq',
        value: false,
    });
    assert.deepEqual(normalizeFilterRule({ field: 'approved', op: 'eq', value: 'true' }, schema), {
        field: 'approved',
        op: 'eq',
        value: true,
    });
    assert.deepEqual(normalizeFilterRule({ field: 'status', op: 'in', value: 'To do, In progress' }, schema), {
        field: 'status',
        op: 'in',
        value: ['To do', 'In progress'],
    });

    const people = [{ id: 2, name: 'Leo Patel' }];
    assert.equal(
        formatFilterSummary({ field: 'approved', op: 'eq', value: false }, schema, people),
        'Approved is No',
    );
    assert.equal(
        formatFilterSummary({ field: 'status', op: 'in', value: ['To do', 'In progress'] }, schema, people),
        'Status is one of To do, In progress',
    );
    assert.equal(
        formatFilterSummary({ field: 'status', op: 'not_in', value: ['Done'] }, schema, people),
        'Status is none of Done',
    );
    assert.equal(
        formatFilterSummary({ field: 'owner', op: 'eq', value: '2' }, schema, people),
        'Owner is Leo Patel',
    );
    assert.equal(
        formatFilterSummary({ field: 'project', op: 'contains', value: '42' }, schema, people, { '42': 'Sailing' }),
        'Project contains Sailing',
    );
    assert.equal(
        formatFilterSummary({ field: 'project', op: 'contains', value: '99' }, schema, people, {}),
        'Project contains Unavailable record',
    );

    const query = viewQuery({
        filters: [
            { field: 'property_status', operator: 'isAny', value: ['To do', 'In progress'] },
            { field: 'property_status', operator: 'isNone', value: ['Done'] },
            { field: 'property_status', operator: 'isAny', value: [] },
        ],
    });
    assert.deepEqual(query.filters, [
        { field: 'status', op: 'in', value: ['To do', 'In progress'] },
        { field: 'status', op: 'not_in', value: ['Done'] },
    ]);
});

test('#51 Preset ownership checks and compatible filter extraction prune stale fields', () => {
    const sharedPreset = { id: 'p1', visibility: 'shared', ownerId: 1 };
    const privatePreset = { id: 'p2', visibility: 'private', ownerId: 3 };

    assert.equal(canModifyPreset(sharedPreset, true, 2), true);
    assert.equal(canModifyPreset(sharedPreset, false, 3), false);
    assert.equal(canModifyPreset(privatePreset, false, 3), true);
    assert.equal(canModifyPreset(privatePreset, true, 1), false);

    const teammateShared = presetVisibilityOptions({
        creating: false,
        canEditDb: true,
        preset: sharedPreset,
        currentUserId: 2,
    });
    assert.equal(teammateShared.canChoosePrivate, false);
    assert.equal(teammateShared.disabled, true);

    const readerPrivate = presetVisibilityOptions({
        creating: false,
        canEditDb: false,
        preset: privatePreset,
        currentUserId: 3,
    });
    assert.equal(readerPrivate.canChooseShared, false);
    assert.equal(readerPrivate.canChoosePrivate, true);
    assert.equal(readerPrivate.disabled, true);

    const schema = [
        { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'] },
        { id: 'approved', name: 'Approved', type: 'boolean' },
    ];
    assert.deepEqual(
        compatiblePresetFilters(
            [
                { field: 'removed_field', op: 'eq', value: 'stale' },
                { field: 'approved', op: 'eq', value: 'false' },
            ],
            [
                { field: 'status', op: 'in', value: ['To do'] },
                { field: 'status', op: 'in', value: [] },
            ],
            schema,
        ),
        [
            { field: 'approved', op: 'eq', value: false },
            { field: 'status', op: 'in', value: ['To do'] },
        ],
    );
});

test('#54 asItem normalizes numeric relation IDs to strings for DataForm multi-select controls', () => {
    const schema = [
        { id: 'tasks', name: 'Tasks', type: 'relation', default: [] },
        { id: 'notes', name: 'Notes', type: 'text', default: '' },
    ];
    const item = asItem({ id: 9, title: 'Project', fields: { tasks: [101, 102], notes: 'Launch' } }, schema);
    assert.deepEqual(item.property_tasks, ['101', '102']);
    assert.equal(item.property_notes, 'Launch');
    const fromEmpty = asItem({ id: 10, title: 'Blank', fields: [] }, schema);
    assert.deepEqual(fromEmpty.property_tasks, []);
    assert.equal(fromEmpty.property_notes, '');
});

test('#58 Translate controlled DataViews state to a bounded server query preserving zero and false', () => {
    const query = viewQuery({
        fields: ['property_cost'], page: 2, perPage: 500, search: 'release',
        sort: { field: 'property_cost', direction: 'desc' },
        filters: [
            { field: 'property_cost', operator: 'greaterThanOrEqual', value: 0 },
            { field: 'property_done', operator: 'is', value: false },
            { field: 'property_due', operator: 'beforeInc', value: '2026-12-17' },
            { field: 'property_status', operator: 'isAny', value: ['Review', 'Done'] },
            { field: 'property_due', operator: 'before' },
        ],
    });
    assert.deepEqual(query, {
        page: 2, perPage: 100, search: 'release',
        sort: [{ field: 'cost', direction: 'desc' }],
        filters: [
            { field: 'cost', op: 'gte', value: 0 },
            { field: 'done', op: 'eq', value: false },
            { field: 'due', op: 'on_or_before', value: '2026-12-17' },
            { field: 'status', op: 'in', value: ['Review', 'Done'] },
        ],
    });
});

test('#45 clearing a numeric or typed property serializes null explicitly while omitting untouched fields', () => {
    const schema = [
        { id: 'priority', name: 'Priority', type: 'number' },
        { id: 'owner', name: 'Owner', type: 'person' },
        { id: 'approved', name: 'Approved', type: 'boolean' },
        { id: 'notes', name: 'Notes', type: 'text' },
        { id: 'tags', name: 'Tags', type: 'tags', options: ['Docs'] },
    ];

    // DataForm clears numbers by emitting undefined for the changed property.
    const clearedNumber = changedProperties({ property_priority: undefined }, schema);
    assert.deepEqual(clearedNumber, { priority: null });
    assert.equal(JSON.stringify({ fields: clearedNumber }), '{"fields":{"priority":null}}');
    assert.equal(Object.hasOwn(clearedNumber, 'notes'), false, 'Untouched fields must stay omitted');

    const zeroAndFalse = changedProperties({ property_priority: 0, property_approved: false }, schema);
    assert.deepEqual(zeroAndFalse, { priority: 0, approved: false }, 'Explicit zero and false values stay distinct from cleared nulls.');
    assert.equal(JSON.stringify({ fields: zeroAndFalse }), '{"fields":{"priority":0,"approved":false}}');

    const clearedAll = changedProperties(
        {
            property_priority: '',
            property_owner: '',
            property_approved: undefined,
            property_notes: undefined,
            property_tags: undefined,
        },
        schema
    );
    assert.deepEqual(clearedAll, {
        priority: null,
        owner: null,
        approved: null,
        notes: '',
        tags: [],
    }, 'Clearing all supported types produces explicit JSON-serializable empty values.');
    assert.equal(normalizeClearedPropertyValue({ type: 'number' }, 5), 5);
});

test('#45 RecordForm field descriptors keep static Edit controls and stable signatures across unchanged refreshes', () => {
    const schema = [
        { id: 'notes', name: 'Notes', type: 'text' },
        { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Review'] },
        { id: 'owner', name: 'Owner', type: 'person' },
        { id: 'priority', name: 'Priority', type: 'number' },
        { id: 'tags', name: 'Tags', type: 'tags', options: ['Docs'] },
        { id: 'parent', name: 'Parent', type: 'relation', targetDb: 12 },
    ];
    const people = [{ id: 1, name: 'admin' }];
    const record = { id: 5, fields: { status: 'To do', notes: 'Draft' } };
    const tagsEdit = () => null;
    const loadOptions = async () => ({ options: [] });

    const fields = describeFormFields({ schema, record, people, loadOptions, tagsEdit });
    for (const field of fields) {
        assert.notEqual(
            typeof field.Edit,
            'object',
            `Field ${field.id} must not use an object Edit config that DataForm wraps into a fresh component per refresh`
        );
    }
    assert.equal(fields.find((f) => f.id === 'property_notes')?.Edit, 'textarea');
    assert.equal(fields.find((f) => f.id === 'property_status')?.Edit, 'select');
    assert.equal(fields.find((f) => f.id === 'property_owner')?.Edit, 'select');
    assert.equal(fields.find((f) => f.id === 'property_parent')?.Edit, 'select');
    assert.equal(fields.find((f) => f.id === 'property_tags')?.Edit, tagsEdit);

    const refreshedSignature = formFieldsSignature(
        structuredClone(schema),
        structuredClone(people),
        { id: 5, fields: { status: 'Review', notes: 'Draft' } }
    );
    assert.equal(formFieldsSignature(schema, people, record), refreshedSignature, 'Fresh object/array references from a background GET refresh must keep the exact same signature.');

    // Actual schema, people, or record changes must invalidate the signature.
    assert.notEqual(
        formFieldsSignature(schema, people, record),
        formFieldsSignature(schema, [...people, { id: 2, name: 'editor' }], record)
    );
    assert.notEqual(
        formFieldsSignature(schema, people, record),
        formFieldsSignature(schema, people, { ...record, id: 6 })
    );
});

test('#47 required status fields fail client validation when cleared while optional status fields allow empty values', () => {
    const optionalSchema = [{ id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'] }];
    const requiredSchema = [
        { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'], required: true },
    ];

    assert.deepEqual(validateRecordValues(optionalSchema, { status: '' }), { valid: true, errors: {} });
    const rejected = validateRecordValues(requiredSchema, { status: '' });
    assert.equal(rejected.valid, false);
    assert.match(rejected.errors.status, /required/i);
    assert.equal(describeProperty(requiredSchema[0]).isValid?.required, true);
});
