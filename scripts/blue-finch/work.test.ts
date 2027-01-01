import assert from 'node:assert/strict';
import test from 'node:test';
import { workReview, pendingMail, needsReview, type Row } from './work.ts';
import { type Person } from './models.ts';
import { runVisit } from './visit.ts';

const members = new Map<number,Person>([[1,'mina'],[2,'jo'],[3,'noor'],[4,'sam']]);
const row = (id: number, owner: number, status = 'Open', editor = 99, revision = 1): Row => ({
    id, dbId: 7, title: 'Private task ' + id, postStatus: 'publish', revision,
    lastEditor: { id: editor }, creator: { id: editor },
    fields: { owner, status, due_date: '2027-01-03', outcome: 'Private outcome' },
});
const first = row(44, 1);
const home = { record: 0, heading: '', table: 0, safe: true };

test('#697 a visible title or a stale route cannot prove discovery. Response and resolution need a matching owner save', () => {
    const shift = workReview(1, new Map([[1,'jo']]), [first, row(45, 2), row(46, 1, 'Done')], 0);
    const wrong = shift.frame({ ...home, heading: first.title });
    assert.equal(wrong.evidence.tasks.length, 1);
    assert.equal(wrong.evidence.tasks[0].discovery, 'unseen');
    assert.equal(shift.frame({ ...home, record: 44, heading: 'Old page' }).focus, undefined);
    assert.equal(shift.frame({ ...home, safe: false }).assist, false);
    const natural = shift.frame({ ...home, record: 44, heading: first.title });
    assert.equal(natural.evidence.tasks[0].discovery, 'found');
    assert.equal(natural.focus, natural.evidence.tasks[0].ref);
    assert.ok(needsReview(natural.evidence, 'jo'));
    assert.doesNotMatch(JSON.stringify(natural), /Private|outcome|2027/);
    shift.saved(row(44, 1, 'Accepted', 1, 2));
    assert.equal(shift.frame(home).evidence.tasks[0].response, 'accepted');
    const done = row(44, 1, 'Done', 1, 3);
    done.fields.evidence = 'Private result';
    shift.saved(done);
    const final = shift.frame(home).evidence;
    assert.equal(final.tasks[0].completed, true);
    assert.equal(needsReview(final, 'jo'), false);
    assert.doesNotMatch(JSON.stringify(final), /Private/);
    shift.saved(row(44,1,'Open',1,4));
    const reopened = shift.frame(home).evidence;
    assert.equal(reopened.tasks[0].completed,undefined);
    assert.ok(needsReview(reopened,'jo'));
});

function completedAssignment() {
    const assigned = row(31,2);
    const shift = workReview(2,members,[assigned],0);
    shift.frame({...home,record:31,heading:assigned.title});
    shift.saved(row(31,2,'Accepted',2,2));
    const done = row(31,2,'Done',2,3);
    done.fields.evidence = 'Room booked';
    shift.saved(done);
    assert.ok(shift.frame(home).evidence.tasks[0].completed);
    return {shift,done};
}

test('#697 a missed revision keeps a verified completion and advances the stored revision', () => {
    const {shift,done} = completedAssignment();
    const latest = {...done,revision:5,fields:{...done.fields,due_date:'2027-01-11'}};
    shift.saved(latest,{title:latest.title,fields:{},revision:4});
    shift.changed(row(31,2,'Open',1,4));
    const evidence = shift.frame(home).evidence;
    assert.equal(evidence.tasks[0].completed,true);
    assert.equal(evidence.tasks[0].response,'accepted');
    assert.equal(evidence.tasks[0].needsResponse,false);
    assert.equal(needsReview(evidence,'jo'),false);
    shift.saved(row(31,2,'Open',2,6));
    assert.equal(shift.frame(home).evidence.tasks[0].completed,undefined);
});

test('#697 a superseding edit can preserve a verified result but cannot create one', () => {
    const {shift,done} = completedAssignment();
    shift.changed({...done,revision:5,lastEditor:{id:1}});
    assert.equal(shift.frame(home).evidence.tasks[0].completed,true);
    const unverified = workReview(2,members,[row(31,2)],0);
    unverified.frame({...home,record:31,heading:done.title});
    unverified.saved(done);
    unverified.saved({...done,revision:5},{title:done.title,fields:{},revision:4});
    const evidence = unverified.frame(home).evidence;
    assert.equal(evidence.tasks[0].completed,undefined);
    assert.ok(needsReview(evidence,'jo'));
});

test('#697 returning to a completed task checks whether a teammate has reopened it', () => {
    const {shift,done} = completedAssignment();
    const view = {...home,record:31,heading:done.title};
    const updated = {...done,revision:5,lastEditor:{id:1}};
    assert.equal(shift.pending(31),done);
    assert.ok(shift.validate(done,updated));
    assert.equal(shift.frame(view).evidence.tasks[0].completed,true);
    shift.frame(home);
    assert.ok(shift.validate(updated,row(31,2,'Open',1,6)));
    const reopened = shift.frame(view).evidence;
    assert.equal(reopened.tasks[0].completed,undefined);
    assert.equal(reopened.tasks[0].status,'Open');
    assert.ok(needsReview(reopened,'jo'));
});

test('#697 a later save cannot keep completion after reopening, reassignment, lost visibility or changed evidence', () => {
    for (const change of [{fields:{status:'Open'}},{fields:{owner:1}},{postStatus:'private'},
        {fields:{evidence:''}},{fields:{evidence:'Another result'}}]) {
        const {shift,done} = completedAssignment();
        const latest = {...done,...change,revision:5,fields:{...done.fields,...change.fields}};
        shift.saved(latest,{title:done.title,fields:{},revision:4});
        const evidence = shift.frame(home).evidence;
        assert.equal(evidence.tasks[0].completed,undefined);
        assert.ok(needsReview(evidence,'jo'));
    }
});

test('#697 owners can confirm a status left by a different editor without changing its value', () => {
    for (const [status,response] of [['Accepted','accepted'],['Blocked','blocked'],['In review','challenged']]) {
        const assigned = row(31,2,status);
        assigned.fields.evidence = 'Prior note';
        const shift = workReview(2,members,[assigned],0);
        const opened = shift.frame({...home,record:31,heading:assigned.title});
        assert.ok(needsReview(opened.evidence,'jo'));
        const saved = {...assigned, revision:2, lastEditor:{id:2}};
        shift.saved(saved,{title:assigned.title,fields:{},revision:assigned.revision});
        const task = shift.frame(home).evidence.tasks[0];
        assert.equal(task.response,response);
        assert.equal(task.needsResponse,false);
        if (status === 'Accepted') {
            shift.saved({...saved, revision:3, fields:{...saved.fields,status:'Done',evidence:'Room booked'}});
            assert.equal(shift.frame(home).evidence.tasks[0].completed, true);
        }
    }
});

test('#697 only an opened, unchanged Edit properties submission can implicitly reconfirm the current version', () => {
    const assigned = row(31,2,'Accepted');
    const body = {title:assigned.title,fields:{},revision:1};
    const saved = {...assigned,revision:2,lastEditor:{id:2}};
    for (const [opened,request,stored] of [
        [false,body,saved], [true,{},saved], [true,{...body,revision:2},saved],
        [true,{...body,title:'Rename'},{...saved,title:'Rename'}],
        [true,{...body,fields:{due_date:'2027-01-11'}},saved],
        [true,body,{...saved,revision:3}], [true,body,{...saved,fields:{...saved.fields,outcome:'Changed'}}],
    ] as const) {
        const shift = workReview(2,members,[assigned],0);
        if (opened) shift.frame({...home,record:31,heading:assigned.title});
        shift.saved(stored,request);
        const task = shift.frame(home).evidence.tasks[0];
        assert.equal(task.response,undefined);
        assert.equal(task.needsResponse,true);
    }
});

test('#697 opening a newer assignment refreshes the version and requires the owner to answer again', () => {
    for (const editor of [2,99]) {
        const assigned = row(31,2,'Accepted',editor);
        const shift = workReview(2,members,[assigned],0);
        const current = {...row(31,2,'Accepted',1,4),title:'Revised assignment'};
        assert.ok(shift.validate(assigned,current));
        assert.equal(shift.frame({...home,record:31,heading:assigned.title}).focus,undefined);
        const opened = shift.frame({...home,record:31,heading:current.title});
        assert.equal(opened.evidence.tasks[0].discovery,'found');
        assert.ok(needsReview(opened.evidence,'jo'));
        shift.saved({...current,revision:5,lastEditor:{id:2}},{title:current.title,fields:{},revision:4});
        const after = shift.frame(home).evidence;
        assert.equal(after.tasks[0].response,'accepted');
        assert.equal(needsReview(after,'jo'),false);
    }
});

test('#697 a later edit invalidates an earlier response even before the next opening', () => {
    for (const [status,response] of [['Accepted','accepted'],['Blocked','blocked'],['In review','challenged']]) {
        const assigned = row(31,2);
        const shift = workReview(2,members,[assigned],0);
        const view = {...home,record:31,heading:assigned.title};
        shift.frame(view);
        const answer = row(31,2,status,2,2);
        answer.fields.evidence = 'Prior note';
        shift.saved(answer);
        assert.equal(shift.frame(home).evidence.tasks[0].response,response);
        const revised = row(31,2,'Accepted',1,3);
        shift.changed(revised);
        const changed = shift.frame(home).evidence.tasks[0];
        assert.equal(changed.response,undefined);
        assert.equal(changed.needsResponse,true);
        assert.equal(changed.status,'changed');
        assert.ok(shift.validate(revised,revised));
        const reopened = shift.frame(view).evidence;
        assert.equal(reopened.tasks[0].response,undefined);
        assert.ok(needsReview(reopened,'jo'));
        shift.saved({...revised,revision:4,lastEditor:{id:2}},{title:revised.title,fields:{},revision:3});
        assert.equal(shift.frame(home).evidence.tasks[0].response,'accepted');
        assert.equal(needsReview(shift.frame(home).evidence,'jo'),false);
    }
});

test('#697 a later owner edit cannot carry an answer across an unseen revision', () => {
    const view = {...home,record:31,heading:'Private task 31'};
    for (const status of ['Accepted','Blocked','In review']) {
        const shift = workReview(2,members,[row(31,2)],0);
        shift.frame(view);
        const answer = row(31,2,status,2,2);
        answer.fields.evidence = 'Prior note';
        shift.saved(answer);
        assert.equal(needsReview(shift.frame(home).evidence,'jo'),false);
        const latest = {...answer,revision:4,fields:{...answer.fields,outcome:'Revised plan',due_date:'2027-01-11'}};
        shift.saved(latest,{fields:{due_date:latest.fields.due_date},revision:3});
        const pending = shift.frame(home).evidence;
        assert.equal(pending.tasks[0].response,undefined);
        assert.equal(pending.tasks[0].needsResponse,true);
        assert.ok(shift.validate(latest,latest));
        assert.ok(needsReview(shift.frame(view).evidence,'jo'));
        shift.saved({...latest,revision:5},{title:latest.title,fields:{},revision:4});
        assert.equal(needsReview(shift.frame(view).evidence,'jo'),false);
    }
});

test('#697 a skipped revision cannot supply a response or authorize completion on the owner’s behalf', () => {
    const accepted = row(31,2,'Accepted',2);
    for (const status of ['Blocked','In review','Done']) {
        const shift = workReview(2,members,[accepted],0);
        shift.frame({...home,record:31,heading:accepted.title});
        const latest = row(31,2,status,2,3);
        latest.fields.due_date = '2027-01-11';
        latest.fields.evidence = 'Another edit';
        const fields = status === 'Done' ? {status} : {due_date:latest.fields.due_date};
        shift.saved(latest,{fields,revision:2});
        const task = shift.frame(home).evidence.tasks[0];
        assert.equal(task.status,status);
        assert.equal(task.response,undefined);
        assert.equal(task.completed,undefined);
        assert.equal(task.needsResponse,true);
    }
});

test('#697 an explicit response to the latest revision still counts after a gap', () => {
    for (const revision of [1,2]) {
        const shift = workReview(2,members,[row(31,2)],0);
        shift.frame({...home,record:31,heading:'Private task 31'});
        shift.saved(row(31,2,'Accepted',2,3),{fields:{status:'Accepted'},revision});
        const task = shift.frame(home).evidence.tasks[0];
        assert.equal(task.response,revision === 2 ? 'accepted' : undefined);
        assert.equal(task.needsResponse,revision !== 2);
    }
});

test('#697 an inline response survives an unchanged first opening but never a newer or reassigned task', () => {
    const accepted = row(31,2,'Accepted',2,2);
    for (const current of [accepted,row(31,2,'Accepted',1,3),row(31,1,'Accepted',1,3)]) {
        const shift = workReview(2,members,[row(31,2)],0);
        shift.saved(accepted);
        assert.equal(shift.frame(home).evidence.tasks[0].response,'accepted');
        shift.validate(accepted,current);
        const opened = shift.frame({...home,record:31,heading:accepted.title}).evidence;
        assert.equal(opened.tasks[0].response,current === accepted ? 'accepted' : undefined);
        assert.equal(needsReview(opened,'jo'),current !== accepted);
    }
});

test('#697 stale, closed, private or reassigned records remain ineligible on opening', () => {
    const assigned = row(31,2,'Accepted',2,3);
    for (const current of [row(31,2,'Accepted',1,2),row(31,2,'Done',1,4),row(31,1,'Accepted',1,4),
        {...assigned,postStatus:'private',revision:4},{...assigned,dbId:8},{...assigned,id:32}]) {
        const shift = workReview(2,members,[assigned],0);
        assert.equal(shift.validate(assigned,current),false);
        const opening = shift.frame({...home,record:31,heading:assigned.title});
        assert.equal(opening.focus,undefined);
        assert.equal(opening.assist,false);
        assert.ok(needsReview(opening.evidence,'jo'));
        shift.saved(row(31,2,'Accepted',2,4),{fields:{status:'Accepted'},revision:3});
        assert.equal(shift.frame(home).evidence.tasks[0].response,undefined);
    }
});

test('#697 status claims, unrelated edits and wrong-owner saves never acknowledge or complete a task', () => {
    for (const change of [row(44,1,'Accepted',2,2), row(44,1,'Accepted',1,1), row(44,2,'Accepted',1,2),
        row(44,1,'Done',1,2), row(44,1,'Blocked',1,2)]) {
        const shift = workReview(1, members, [first], 0);
        shift.frame({ ...home, record: 44, heading: first.title });
        shift.saved(change);
        const t = shift.frame(home).evidence.tasks[0];
        assert.equal(t.response, undefined);
        assert.equal(t.completed, undefined);
    }
});

test('#697 a verified handoff belongs to one open parent and a direct report. The recipient discovers it on a later shift', () => {
    const shift = workReview(1, members, [first], 0);
    const { focus } = shift.frame({ ...home, record: 44, heading: first.title });
    shift.saved(row(44, 1, 'Accepted', 1, 2));
    const child = row(47, 2, 'Open', 1);
    child.fields.outcome = focus + ' Check the room';
    shift.saved({ ...child, id: 48, fields: { ...child.fields, owner: 3 } });
    shift.saved({ ...child, id: 49, fields: { ...child.fields, due_date: '' } });
    shift.saved(row(50, 2, 'Open', 1));
    assert.deepEqual(shift.frame(home).evidence.delegated, []);
    shift.saved(child);
    const next = workReview(2, members, [first, child], 0).frame(home);
    assert.deepEqual(shift.frame(home).evidence.delegated, [{ from:focus, to:'jo', task:next.evidence.tasks[0].ref }]);
    assert.ok(next.assist);
    assert.ok(needsReview(next.evidence,'jo'));
});

test('#697 simulated replies only clear earlier messages in the same thread with the same correspondent', () => {
    const msg = (id:number, from:string, to:string) => ({...row(id,1), title:'one', fields:{from,to}});
    const a='mina@bfw.invalid', b='jo@bfw.invalid', c='venue@guest.invalid';
    const rows = [msg(4,a,c),msg(1,b,a),msg(2,c,a),{...msg(3,a,b),title:'two'}];
    assert.equal(pendingMail('mina', rows), 1);
    assert.equal(pendingMail('mina', [...rows,msg(5,a,b)]), 0);
    assert.equal(pendingMail('mina', [...rows,msg(5,a,b),msg(6,c,a)]), 1);
});

test('#697 a reason must accompany a blocker or challenge, even when status and evidence save separately', () => {
    for (const [status,response] of [['Blocked','blocked'],['In review','challenged']]) {
        const shift = workReview(2,members,[row(31,2)],1);
        shift.frame({ ...home, record:31, heading:'Private task 31' });
        shift.saved(row(31,2,status,2,2));
        assert.ok(needsReview(shift.frame(home).evidence,'jo'));
        const explained = row(31,2,status,2,3);
        explained.fields.evidence = 'Private constraint';
        shift.saved(explained);
        assert.equal(shift.frame(home).evidence.tasks[0].response,response);
        assert.ok(needsReview(shift.frame(home).evidence,'jo'));
        assert.ok(needsReview(shift.frame({...home,table:8},8).evidence,'jo'));
        assert.equal(needsReview(shift.frame({...home,table:8,heading:'Email'},8).evidence,'jo'),false);
    }
});

test('#697 both managers must receive a handoff. The next shift retains assignments and existing links', () => {
    const roster = new Map<number,Person>([...members,[5,'alex']]);
    const parent = row(55,5,'Accepted',5);
    const screen = {...home,record:55,heading:parent.title};
    const shift = workReview(5,roster,[parent],0);
    const tag = shift.frame(screen).focus;
    const children = [row(56,1,'Open',5),row(57,3,'Open',5)];
    for (const child of children) child.fields.outcome = tag + ' Bring the decision';
    shift.saved(children[0]);
    assert.ok(needsReview(shift.frame(home).evidence,'alex'));
    shift.saved(children[1]);
    assert.equal(needsReview(shift.frame(home).evidence,'alex'),false);
    const later = workReview(5,roster,[parent,...children],0);
    assert.ok(needsReview(later.frame(home).evidence,'alex'));
    const next = later.frame(screen);
    assert.equal(next.focus,tag);
    assert.equal(next.evidence.delegated.length,0);
    assert.equal(needsReview(next.evidence,'alex'),false);
});

test('#697 the instructor must respond privately and a note cannot verify a shared save', async () => {
    for (const valid of [false,true]) {
        const assigned = row(32,4);
        const shift = workReview(4,members,[assigned],0);
        const review = shift.frame({...home,record:32,heading:assigned.title});
        const outcome = await runVisit({ actor:'sam', id:'visit', build:'mock', goal:'A new scenario', journal:[] }, {
            async capture() { return {png:Buffer.alloc(1),height:840,width:1180,observation:'Task',review}; },
            async perform() { throw Error('Unexpected shared action'); },
        }, async visit => {
            const task = visit.work!.tasks[0];
            assert.equal(task.privateResponse,valid ? 'accepted' : undefined);
            assert.equal(task.response,undefined);
            assert.doesNotMatch(visit.goal,/new scenario/);
        }, async () => ({kind:'completed',x:0,y:0,text:valid ? review.focus+' accepted' : 'I read it'}),Date.now);
        assert.equal(outcome,valid ? 'completed' : 'deferred');
    }
});

test('#697 a changed assignment cannot prevent discovery of the next one', () => {
    const later = row(45,1);
    for (const opened of [true,false]) {
        const shift = workReview(1,members,[first,later],0);
        if (opened) shift.frame({...home,record:44,heading:first.title});
        shift.changed(row(44,2,'Open',3,2));
        assert.equal(shift.missing(),later);
        shift.saved(row(44,1,'Accepted',1,3));
        assert.equal(shift.frame(home).evidence.tasks[0].response,undefined);
    }
});

test('#697 finding a later assignment first does not interrupt an unanswered task with a shortcut', () => {
    const later = row(45,1);
    const shift = workReview(1,members,[first,later],0);
    assert.equal(shift.frame({...home,record:45,heading:later.title}).assist,false);
    assert.equal(shift.frame(home).assist,false);
    shift.saved(row(45,1,'Accepted',1,2));
    assert.equal(shift.frame(home).assist,true);
});

test('#697 #756 completion restores mail and then the scenario on subsequent visits without switching mid-visit', async () => {
    const assigned = row(31,2,'Accepted',2);
    const done = row(31,2,'Done',2,2);
    done.fields.evidence = 'Ready';
    const brief = {actor:'jo' as const,id:'finish',build:'test',goal:'Prepare a new class',journal:[]};
    for (const [source,waiting,step] of [[assigned,0,'deliver'],[done,1,'reply'],[done,0,'prepare']] as const) {
        const shift = workReview(2,members,[source],waiting);
        const goals: string[] = [];
        const outcome = await runVisit(brief, {
            async capture() {
                const view = waiting ? {...home,table:8,heading:'Email'} : {...home,record:31,heading:assigned.title};
                return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review:shift.frame(view,8)};
            },
            async perform() {
                if (source === assigned) shift.saved(done);
                return 'Clicked';
            },
        }, async visit => {
            assert.equal(visit.objective,step);
            assert.equal(visit.goal,goals[0]);
            assert.equal(visit.requestedOutcome,'completed');
            if (source === assigned) assert.ok(visit.work?.tasks[0].completed);
        }, async req => {
            goals.push((req.input as {goal:string}).goal);
            return {kind:goals.length === 1 ? 'click' : 'completed',x:0,y:0,text:'Finished'};
        },Date.now);
        assert.equal(goals[0],goals[1]);
        if (step === 'reply') assert.match(goals[0],/unanswered Email/);
        if (step === 'prepare') assert.equal(goals[0],brief.goal);
        assert.equal(outcome,step === 'deliver' ? 'completed' : 'deferred');
    }
});

test('#697 use at most one shortcut after five actions and keep the original action limit', async () => {
    const shift = workReview(1,members,[first],0);
    let turns = 0;
    let calls = 0;
    const outcome = await runVisit({ actor:'mina', id:'visit', build:'mock', goal:'A new scenario', journal:[] }, {
        async capture() { return {png:Buffer.from([turns]),height:840,width:1180,observation:'Home',review:shift.frame(home)}; },
        async perform(_, action) {
            if (action.kind === 'assist') {
                assert.equal(turns,5);
                assert.ok(shift.missed(first,first));
            }
            turns++;
            return 'Waiting for display';
        },
    }, async v => {
        assert.equal(v.work?.tasks[0].discovery,'missed');
        assert.equal(v.evidence.length,52);
    }, async () => {
        calls++;
        return {kind:'wait',x:0,y:0,text:''};
    },Date.now);
    assert.equal(turns,25);
    assert.equal(calls,24);
    assert.equal(outcome,'interrupted');
});

test('#756 a verified acceptance counts as progress and the next visit starts at delegation', async () => {
    const accepted = row(44,1,'Accepted',1,2);
    const brief = {actor:'mina' as const,id:'manager',build:'test',goal:'New scenario',journal:[]};
    for (const [source,objective] of [[first,'respond'],[accepted,'delegate']] as const) {
        const shift = workReview(1,members,[source],1);
        let actions = 0;
        const prompts: string[] = [];
        const outcome = await runVisit(brief,{
            async capture() {
                const review = shift.frame({...home,record:44,heading:source.title});
                return {png:Buffer.alloc(1),height:840,width:1180,observation:'Task',review};
            },
            async perform() {
                if (source === first) shift.saved(accepted);
                else {
                    const child = row(50,2,'Open',1);
                    child.fields.outcome = shift.frame(home).evidence.tasks[0].ref+' Confirm seating';
                    shift.saved(child);
                }
                return 'Clicked Save';
            },
        },async visit => {
            assert.equal(visit.outcome,'progressed');
            assert.equal(visit.requestedOutcome,'completed');
            assert.equal(visit.objective,objective);
            assert.equal(visit.work!.delegated.length,source === first ? 0 : 1);
            assert.ok(needsReview(visit.work!, 'mina'));
        }, async ({input}) => {
            const prompt = input as {objective:string;goal:string};
            prompts.push(prompt.objective);
            assert.doesNotMatch(prompt.goal,/New scenario|Email/);
            return {kind:actions++ ? 'completed':'click',x:0,y:0,text:'Ready'};
        }, Date.now);
        assert.equal(outcome,'progressed');
        assert.deepEqual(prompts,[objective,objective]);
    }
});

test('#756 two failed attempts redirect the actor and suppress the third even when control ids change', async () => {
    const attempts: string[] = [];
    let turn = 0;
    await runVisit({actor:'jo',id:'stuck',build:'test',goal:'Check bookings',journal:[]},{
        async capture() {
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Home',
                controls:[{id:turn+1,kind:'activate',label:'Filter'},{id:100,kind:'activate',label:'Search'}]};
        },
        async perform(_,action) {
            assert.equal(action.kind,'activate');
            attempts.push(action.x === 100 ? 'Search' : 'Filter');
            return 'Clicked control';
        },
    }, async v => {
        assert.match(v.evidence.join(' '),/Repeated action skipped/);
        assert.equal(v.requestedOutcome,'blocked');
        assert.equal(v.outcome,'blocked');
    },async ({input}) => {
        turn++;
        if (turn === 3) assert.match(JSON.stringify(input),/different approach/);
        if (turn === 5) return {kind:'blocked',x:0,y:0,text:'No results'};
        return {kind:'activate',x:turn === 4 ? 100 : turn,y:0,text:''};
    },Date.now);
    assert.deepEqual(attempts,['Filter','Filter','Search']);
});

test('#756 genuine scrolling continues even when the visible text excerpt is unchanged', async () => {
    let moves = 0;
    await runVisit({actor:'leo',id:'moving',build:'test',goal:'Check handbook',journal:[]},{
        async capture() { return {png:Buffer.from([moves]),height:840,width:1180,observation:'Home'}; },
        async perform() { moves++; return 'Scrolled down'; },
    },async v => assert.equal(v.outcome,'completed'),async () =>
        ({kind:moves === 4 ? 'completed':'scroll',text:'down',x:0,y:0}), Date.now);
    assert.equal(moves,4);
});

test('#756 a verified blocker or challenge is different from abandoning a task', async () => {
    for (const [status,outcome] of [['Blocked','blocked'],['In review','progressed'],['Accepted','progressed']] as const) {
        const shift = workReview(1,members,[first],0);
        const saved = row(44,1,status,1,2);
        saved.fields.evidence = 'Timing needs a decision';
        let sent = false;
        await runVisit({actor:'mina',id:'partial',build:'test',goal:'New scenario',journal:[]},{
            async capture() {
                const review = shift.frame({...home,record:44,heading:first.title});
                return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review};
            },
            async perform() {
                sent = true;
                shift.saved(saved);
                return 'Clicked Save';
            },
        },async visit => {
            assert.equal(visit.requestedOutcome,'deferred');
            assert.equal(visit.outcome,outcome);
            assert.ok(visit.work?.tasks[0].response);
        },async () => ({kind:sent?'deferred':'click',x:0,y:0,text:'More to do'}),Date.now);
    }
});

test('#756 a premature deferral gets one concrete alternative, never a request to repeat a save', async () => {
    for (const attempted of [0,1]) {
        const shift = workReview(2,members,[],1);
        let calls = 0;
        const outcome = await runVisit({actor:'jo',id:'queue',build:'test',goal:'New scenario',journal:[]},{
            async capture() {
                const review = shift.frame(home);
                review.evidence.otherWrites = {attempted,httpOk:0};
                return {png:Buffer.alloc(1),height:840,width:1180,observation:'Home',review};
            },
            async perform() { assert.fail('Unexpected automatic gesture'); },
        },async visit => {
            assert.equal(visit.requestedOutcome,'deferred');
        },async ({input}) => {
            if (calls++) assert.match(JSON.stringify(input),/specific blocker/);
            return {kind:'deferred',x:0,y:0,text:'Check later'};
        },Date.now);
        assert.equal(outcome,'deferred');
        assert.equal(calls,attempted ? 1 : 2);
    }
});

test('#756 a revised assignment needs a response before the manager can resume delegation', async () => {
    const accepted = row(44,1,'Accepted',1,2);
    const shift = workReview(1,members,[accepted],0);
    const prompts: string[] = [];
    const outcome = await runVisit({actor:'mina',id:'revised',build:'test',goal:'Workshop',journal:[]},{
        async capture() {
            if (prompts.length) shift.validate(accepted,row(44,1,'Open',99,3));
            const review = shift.frame(prompts.length ? {...home,record:44,heading:accepted.title} : home);
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review};
        },
        async perform() { return 'Clicked task'; },
    },async () => {},async ({input}) => {
        prompts.push((input as {objective:string}).objective);
        return {kind:prompts.length === 1?'click':'blocked',x:0,y:0,text:'Revised'};
    },Date.now);
    assert.equal(outcome,'blocked');
    assert.deepEqual(prompts,['delegate','respond']);
});

test('#756 a verified reply or unrelated note cannot satisfy the assignment objective', async () => {
    for (const [actor,status,objective] of [['mina','Open','respond'],['mina','Accepted','delegate'],['jo','Accepted','deliver']] as const) {
        const owner = actor === 'mina' ? 1 : 2;
        for (const replies of [0,1]) {
            const source = row(44,owner,status,owner);
            const review = workReview(owner,members,[source],objective === 'deliver' ? 0 : replies).frame({...home,record:44,heading:source.title});
            const prompts: unknown[] = [];
            const outcome = await runVisit({actor,id:'unrelated',build:'test',goal:'Workshop',journal:[]},{
                async capture() {
                    return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review};
                },
                async perform() {
                    review.evidence.replies = replies;
                    review.evidence.otherWrites = {attempted:1,httpOk:1};
                    return 'Clicked Save';
                },
            },async v => assert.equal(v.objective,objective),async ({input}) => {
                prompts.push(input);
                return {kind:prompts.length === 1 ? 'click':'completed',x:0,y:0,text:'Finished'};
            },Date.now);
            assert.equal(outcome,'deferred');
            assert.doesNotMatch(JSON.stringify(prompts),/Finish now/);
        }
    }
});

test('#756 delivery progress needs an owner save of new Evidence on the opened accepted task', async () => {
    for (const kind of ['confirmed','empty','unsubmitted','stale'] as const) {
        const accepted = row(44,2,'Accepted',2);
        const shift = workReview(2,members,[accepted],0);
        const saved = row(44,2,'Accepted',2,2);
        saved.fields.evidence = kind === 'empty' ? ' ' : 'Drafted a checklist';
        let sent = false;
        const outcome = await runVisit({actor:'jo',id:'partial',build:'test',goal:'Workshop',journal:[]},{
            async capture() {
                const review = shift.frame({...home,record:44,heading:accepted.title});
                return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review};
            },
            async perform() {
                sent = true;
                shift.saved(saved,{revision:1,fields:kind === 'unsubmitted' ? {} : {evidence:saved.fields.evidence}});
                if (kind === 'stale') shift.changed(row(44,1,'Open',1,3));
                return 'Clicked Save';
            },
        },async v => {
            assert.equal(v.work?.tasks[0].completed,undefined);
            assert.equal(v.work?.tasks[0].response,undefined);
            assert.doesNotMatch(JSON.stringify(v.work),/checklist/);
        },async () => ({kind:sent?'completed':'click',x:0,y:0,text:'Finished'}),Date.now);
        assert.equal(outcome,kind === 'confirmed' ? 'progressed' : 'deferred');
    }
});

test('#756 a slow save can finish after three unchanged waits without resubmitting', async () => {
    const shift = workReview(1,members,[first],0);
    let waits = 0, writes = 0;
    const outcome = await runVisit({actor:'mina',id:'slow',build:'test',goal:'Workshop',journal:[]},{
        async capture() {
            const review = shift.frame({...home,record:44,heading:first.title});
            review.evidence.writeChecks = {attempted:writes,readBack:waits===3 ? 1 : 0};
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review};
        },
        async perform(_,action) {
            if (action.kind === 'click') writes++;
            if (action.kind === 'wait' && ++waits === 3) shift.saved(row(44,1,'Accepted',1,2));
            return 'Waiting for display';
        },
    },async () => {},async () => ({kind:!writes?'click':waits<3?'wait':'completed',x:0,y:0,text:''}),Date.now);
    assert.equal(writes,1);
    assert.equal(waits,3);
    assert.equal(outcome,'progressed');
});

test('#756 an early blocked response gets the missed assignment shortcut once', async () => {
    const shift = workReview(1,members,[first],0);
    let shortcuts = 0;
    const outcome = await runVisit({actor:'mina',id:'lost',build:'test',goal:'Workshop',journal:[]},{
        async capture() {
            const screen = shortcuts ? {...home,record:44,heading:first.title} : home;
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review:shift.frame(screen)};
        },
        async perform(_,action) {
            assert.equal(action.kind,'assist');
            assert.ok(shift.missed(first,first));
            shortcuts++;
            return 'Discovery missed. Used the internal task shortcut.';
        },
    },async v => assert.equal(v.work?.tasks[0].discovery,'assisted'),
    async () => ({kind:'blocked',x:0,y:0,text:'Need help'}),Date.now);
    assert.equal(shortcuts,1);
    assert.equal(outcome,'blocked');
});

test('#756 completing an already accepted task cannot answer a different assignment', async () => {
    const waiting = row(44,2);
    const accepted = row(45,2,'Accepted',2);
    const shift = workReview(2,members,[waiting,accepted],0);
    let wrote = false, helped = false;
    const outcome = await runVisit({actor:'jo',id:'two',build:'test',goal:'Workshop',journal:[]},{
        async capture() {
            const screen = !wrote ? {...home,record:45,heading:accepted.title} :
                helped ? {...home,record:44,heading:waiting.title} : home;
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Workspace',review:shift.frame(screen)};
        },
        async perform(_,action) {
            if (action.kind === 'assist') {
                assert.ok(shift.missed(waiting,waiting));
                helped = true;
                return 'Used shortcut';
            }
            const done = row(45,2,'Done',2,2);
            done.fields.evidence = 'Ready';
            shift.saved(done);
            wrote = true;
            return 'Clicked Save';
        },
    },async v => {
        assert.equal(v.work?.tasks[1].completed,true);
        assert.equal(v.work?.tasks[0].needsResponse,true);
    },async ({input}) => {
        assert.equal((input as {objective:string}).objective,'respond');
        assert.doesNotMatch(JSON.stringify(input),/Finish now/);
        return {kind:wrote?'completed':'click',x:0,y:0,text:'Finished'};
    },Date.now);
    assert.ok(helped);
    assert.equal(outcome,'deferred');
});

test('#756 a finished unconfirmed write preserves the warning without preventing recovery', async () => {
    const shift = workReview(1,members,[first],0);
    let calls = 0, helped = false;
    const outcome = await runVisit({actor:'mina',id:'retry',build:'test',goal:'Workshop',journal:[]},{
        async capture() {
            const review = shift.frame(helped ? {...home,record:44,heading:first.title} : home);
            review.saving = calls < 3;
            review.evidence.writeChecks = {attempted:1,readBack:0};
            return {png:Buffer.alloc(1),height:840,width:1180,observation:'Home',review};
        },
        async perform(_,action) {
            if (action.kind === 'assist') {
                assert.equal(calls,3);
                assert.ok(shift.missed(first,first));
                helped = true;
                return 'Used shortcut';
            }
            assert.equal(action.kind,'wait');
            return 'Waited';
        },
    },async v => assert.deepEqual(v.work?.writeChecks,{attempted:1,readBack:0}),
    async () => ({kind:++calls<=3?'wait':'blocked',x:0,y:0,text:'Cannot save'}),Date.now);
    assert.ok(helped);
    assert.equal(outcome,'blocked');
});
