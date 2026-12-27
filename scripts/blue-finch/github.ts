import { spawnSync } from 'node:child_process';

type Query = <T>(query: string, variables?: Record<string, string | null>, project?: boolean) => T;

// gh reads its normal Keychain credential. If configured, use a separate credential
// for the organization project. Keep model keys and gh's raw stderr out of this boundary.
const graphql: Query = (query, variables = {}, project = false) => {
    const { HOME, PATH, GH_CONFIG_DIR, GH_TOKEN, GITHUB_TOKEN, BLUE_FINCH_PROJECT_TOKEN } = process.env;
    const token = (project && BLUE_FINCH_PROJECT_TOKEN) || GH_TOKEN || GITHUB_TOKEN;
    const result = spawnSync('gh', ['api', 'graphql', '--hostname', 'github.com', '--input', '-'], {
        input: JSON.stringify({ query, variables }), encoding: 'utf8',
        timeout: 45000, maxBuffer: 16 * 1024 * 1024,
        env: { HOME, PATH, GH_CONFIG_DIR, GH_TOKEN: token, GH_PROMPT_DISABLED: '1' },
    });
    const output = result.stdout || '';
    if (result.status !== 0 || !output) {
        if (project && /INSUFFICIENT_SCOPES|requires.*project/i.test(output + result.stderr)) {
            throw Error('GitHub project scope required');
        }
        throw Error('GitHub request failed');
    }
    const { data, errors } = JSON.parse(output);
    if (!data || errors?.length) throw Error('GitHub returned an incomplete result');
    return data;
};

export type Ticket = { id: string; number: number; title: string; body: string; state: 'OPEN' | 'CLOSED' };
type List = {
    id: string; nameWithOwner: string; isPrivate: boolean; hasIssuesEnabled: boolean;
    label: { id: string; name: string } | null;
    issues: { nodes: Ticket[]; pageInfo: { hasNextPage: boolean; endCursor: string | null } };
};
export type Board = { id: string; field: string; backlog: string };
type Project = {
    id: string; number: number; closed: boolean; viewerCanUpdate: boolean;
    field: { id: string; options: { id: string; name: string }[] };
};

export function github(run: Query = graphql, approvedPublicRepo?: string) {
    let labelId: string | undefined;
    let filingRepo: string | undefined;
    const confirmed = new Set<string>();
    return {
        list() {
            labelId = undefined;
            filingRepo = undefined;
            const issues: Ticket[] = [];
            let cursor: string | null = null;
            let first: List | undefined;
            while (true) {
                const repo: List = run<{ repository: List }>(
                    'query Issues($cursor:String){repository(owner:"WEELO-Factory",name:"wp-mem"){' +
                    'id nameWithOwner isPrivate hasIssuesEnabled label(name:"blue-finch"){id name} ' +
                    'issues(first:100,after:$cursor,orderBy:{field:CREATED_AT,direction:ASC}){' +
                    'nodes{id number title body state} pageInfo{hasNextPage endCursor}}}}', { cursor },
                ).repository;
                if (repo?.nameWithOwner !== 'WEELO-Factory/wp-mem' || !repo.id ||
                    typeof repo.isPrivate !== 'boolean' || !repo.hasIssuesEnabled) {
                    throw Error('Expected the wp-mem repository with issues enabled');
                }
                if (!repo.label?.id || repo.label.name !== 'blue-finch') throw Error('Missing blue-finch issue label');
                first ??= repo;
                if (repo.id !== first.id || repo.isPrivate !== first.isPrivate || repo.label.id !== first.label?.id) {
                    throw Error('Repository changed while reading issues');
                }
                issues.push(...repo.issues.nodes);
                const page = repo.issues.pageInfo;
                if (!page.hasNextPage) {
                    // An operator may allow public filing for one immutable GitHub repository ID.
                    const canFile = repo.isPrivate || repo.id === approvedPublicRepo;
                    labelId = repo.label.id;
                    if (canFile) filingRepo = repo.id;
                    return { repo: repo.id, issues, canFile };
                }
                if (!page.endCursor || cursor === page.endCursor) throw Error('Incomplete issue list');
                cursor = page.endCursor;
            }
        },
        create(repo: string, title: string, body: string): Ticket {
            if (!labelId) throw Error('Resolve the blue-finch label before filing');
            if (!filingRepo || repo !== filingRepo) throw Error('Issue filing is not enabled for this repository');
            const { createIssue } = run<{ createIssue: { issue: Ticket & { labels: { nodes: { id: string }[] } } } }>(
                'mutation File($repo:ID!,$title:String!,$body:String!,$label:ID!){' +
                'createIssue(input:{repositoryId:$repo,title:$title,body:$body,labelIds:[$label]}){' +
                'issue{id number title body state labels(first:20){nodes{id}}}}}',
                { repo, title, body, label: labelId },
            );
            if (!createIssue?.issue?.id) throw Error('Missing issue receipt');
            if (createIssue.issue.labels?.nodes.some(l => l.id === labelId)) confirmed.add(createIssue.issue.id);
            return createIssue.issue;
        },
        board(): Board {
            const { organization } = run<{ organization: { login: string; projectV2: Project } }>(
                'query Roadmap{organization(login:"WEELO-Factory"){login projectV2(number:1){id number closed viewerCanUpdate ' +
                'field(name:"Status"){... on ProjectV2SingleSelectField{id options{id name}}}}}}', {}, true,
            );
            const project = organization?.projectV2;
            if (organization?.login !== 'WEELO-Factory' || project?.number !== 1 || !project.id ||
                project.closed || !project.viewerCanUpdate) {
                throw Error('Cannot update WEELO-Factory project 1');
            }
            const backlog = project.field?.options.filter(o => o.name === 'Backlog');
            if (backlog?.length !== 1) throw Error('Expected one Backlog status on WEELO-Factory project 1');
            return { id: project.id, field: project.field.id, backlog: backlog[0].id };
        },
        add(board: Board, issue: string) {
            // A crash or lost response can leave the label receipt unverified.
            // Reapplying only our own label preserves any maintainer labels.
            if (!confirmed.has(issue)) {
                if (!labelId) this.list();
                const result = run<{ addLabelsToLabelable: { labelable: { labels: { nodes: { name: string }[] } } } }>(
                    'mutation Tag($issue:ID!,$label:ID!){addLabelsToLabelable(input:{labelableId:$issue,labelIds:[$label]}){' +
                    'labelable{labels(first:100){nodes{name}}}}}', { issue, label: labelId! },
                );
                if (!result.addLabelsToLabelable.labelable.labels.nodes.some(l => l.name === 'blue-finch')) {
                    throw Error('Issue label unconfirmed');
                }
                confirmed.add(issue);
            }
            return run<{ addProjectV2ItemById: { item: { id: string } } }>(
                'mutation Add($project:ID!,$issue:ID!){' +
                'addProjectV2ItemById(input:{projectId:$project,contentId:$issue}){item{id}}}',
                { project: board.id, issue }, true,
            ).addProjectV2ItemById.item.id;
        },
        status(board: Board, item: string, issue: string) {
            const { node } = run<{ node: {
                project: { id: string }; content: { id: string; state: string };
                status: { optionId: string } | null;
            } }>(
                'query Check($item:ID!){node(id:$item){... on ProjectV2Item{project{id} content{... on Issue{id state}} ' +
                'status:fieldValueByName(name:"Status"){... on ProjectV2ItemFieldSingleSelectValue{optionId}}}}}',
                { item }, true,
            );
            if (node?.project?.id !== board.id || node.content?.id !== issue || node.content.state !== 'OPEN') {
                throw Error('Expected the open issue on the wp-mem roadmap');
            }
            return node.status?.optionId ?? null;
        },
        setBacklog(board: Board, item: string) {
            run('mutation Backlog($project:ID!,$item:ID!,$field:ID!,$option:String!){' +
                'updateProjectV2ItemFieldValue(input:{projectId:$project,itemId:$item,fieldId:$field,' +
                'value:{singleSelectOptionId:$option}}){projectV2Item{id}}}',
                { project: board.id, item, field: board.field, option: board.backlog }, true);
        },
    };
}

export type Tracker = ReturnType<typeof github>;
