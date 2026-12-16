import test from 'node:test';
import assert from 'node:assert/strict';
import { asItem, changedProperties, describeProperty, viewQuery } from '../scripts/dataviews/fields.mjs';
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
