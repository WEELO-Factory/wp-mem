import test from 'node:test';
import assert from 'node:assert/strict';
import {
    asItem,
    changedProperties,
    describeProperty,
    normalizeTagTokens,
    tagTokens,
    validateRecordValues,
    validateTagsValue,
    viewQuery,
} from '../scripts/dataviews/fields.mjs';
import { chooseLayout } from '../src/admin/databases.mjs';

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

    // Clearing tags or using free-form tags (when no options are constrained) is valid.
    assert.deepEqual(validateTagsValue([], allowed), { valid: true, invalid: [], message: '' });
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

test('#50 DataViews only offers operators supported by each database property', () => {
    const people = [{ id: 3, name: 'Owner' }];
    const person = describeProperty({ id: 'assignee', name: 'Assignee', type: 'person' }, people);
    assert.deepEqual(person.elements, [{ label: 'Owner', value: 3 }]);
    assert.deepEqual(person.filterBy.operators, ['is', 'isNot']);
    const date = describeProperty({ id: 'due', type: 'date' });
    assert.ok(date.filterBy.operators.includes('beforeInc'));
    assert.equal(describeProperty({ id: 'link', type: 'relation' }).filterBy, false);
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
