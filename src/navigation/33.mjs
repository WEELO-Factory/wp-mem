function clonePage(page) {
    return page ? { ...page } : null;
}

function cloneInbox(inboxNotes) {
    return Array.isArray(inboxNotes) ? inboxNotes.map((note) => ({ ...note })) : [];
}

function cloneProjects(projects) {
    return Array.isArray(projects)
        ? projects.map((project) => ({
              ...project,
              members: Array.isArray(project.members) ? [...project.members] : [],
              tasks: Array.isArray(project.tasks) ? project.tasks.map((task) => ({ ...task })) : [],
          }))
        : [];
}

/**
 * Capture a quick note to the inbox or a task to an accessible project without altering the active draft.
 *
 * @param {object} [input]
 * @param {string} [input.actorId]
 * @param {string} [input.capturedAt]
 * @param {string} [input.nextId]
 * @param {object|null} [input.currentPage]
 * @param {{kind: 'note'|'task', text: string, projectId?: string|null}} input.capture
 * @param {Array<Record<string, any>>} [input.inboxNotes]
 * @param {Array<Record<string, any>>} [input.projects]
 */
export function quickCaptureItem({
    actorId,
    capturedAt,
    nextId,
    currentPage = null,
    capture = /** @type {any} */ ({}),
    inboxNotes = [],
    projects = [],
} = /** @type {any} */ ({})) {
    const preservedPage = clonePage(currentPage);
    const nextInboxNotes = cloneInbox(inboxNotes);
    const nextProjects = cloneProjects(projects);

    const text = typeof capture?.text === 'string' ? capture.text.trim() : '';
    if (!text) {
        return {
            ok: false,
            error: 'empty_text',
            created: null,
            currentPage: preservedPage,
            inboxNotes: nextInboxNotes,
            projects: nextProjects,
        };
    }

    const kind = capture?.kind;

    if (kind === 'note') {
        const entry = {
            id: nextId,
            text,
            authorId: actorId,
            createdAt: capturedAt,
        };

        if (!nextInboxNotes.some((item) => item.id === nextId)) {
            nextInboxNotes.push(entry);
        }

        return {
            ok: true,
            error: null,
            created: {
                id: nextId,
                kind: 'note',
                text,
                projectId: null,
                authorId: actorId,
                createdAt: capturedAt,
            },
            currentPage: preservedPage,
            inboxNotes: nextInboxNotes,
            projects: nextProjects,
        };
    }

    if (kind === 'task') {
        const targetProject = nextProjects.find((project) => project.id === capture.projectId);
        const canWrite = Boolean(targetProject) && targetProject.members.includes(actorId);

        if (!canWrite) {
            return {
                ok: false,
                error: 'project_not_accessible',
                created: null,
                currentPage: preservedPage,
                inboxNotes: nextInboxNotes,
                projects: nextProjects,
            };
        }

        const taskEntry = {
            id: nextId,
            text,
            authorId: actorId,
            createdAt: capturedAt,
        };

        if (!targetProject.tasks.some((task) => task.id === nextId)) {
            targetProject.tasks.push(taskEntry);
        }

        return {
            ok: true,
            error: null,
            created: {
                id: nextId,
                kind: 'task',
                text,
                projectId: targetProject.id,
                authorId: actorId,
                createdAt: capturedAt,
            },
            currentPage: preservedPage,
            inboxNotes: nextInboxNotes,
            projects: nextProjects,
        };
    }

    return {
        ok: false,
        error: 'invalid_capture_kind',
        created: null,
        currentPage: preservedPage,
        inboxNotes: nextInboxNotes,
        projects: nextProjects,
    };
}
