/**
 * Resolve in-product help guidance for a topic and verify every referenced UI control is visible.
 *
 * @param {object} [input]
 * @param {string} [input.topic]
 * @param {string[]} [input.visibleControls]
 * @param {Array<{id?: string, topic: string, title: string, docUrl: string, steps?: Array<{instruction: string, control: string}>}>} [input.helpTopics]
 */
export function resolveHelpGuidance({ topic, visibleControls = [], helpTopics = [] } = /** @type {any} */ ({})) {
    const normalizedTopic = typeof topic === 'string' ? topic.trim().toLowerCase() : '';

    const matched =
        helpTopics.find((entry) => entry?.topic === topic) ??
        helpTopics.find((entry) => typeof entry?.topic === 'string' && entry.topic.trim().toLowerCase() === normalizedTopic);

    if (!matched) {
        return {
            found: false,
            topic,
            title: null,
            docUrl: null,
            steps: [],
            missingControls: [],
            guidanceAccurate: false,
        };
    }

    const visibleSet = new Set(Array.isArray(visibleControls) ? visibleControls : []);
    const missingControls = [];
    const missingSet = new Set();

    const steps = (Array.isArray(matched.steps) ? matched.steps : []).map((step) => {
        const controlVisible = visibleSet.has(step.control);
        if (!controlVisible && step.control && !missingSet.has(step.control)) {
            missingSet.add(step.control);
            missingControls.push(step.control);
        }

        return {
            instruction: step.instruction,
            control: step.control,
            controlVisible,
        };
    });

    return {
        found: true,
        topic: matched.topic,
        title: matched.title,
        docUrl: matched.docUrl,
        steps,
        missingControls,
        guidanceAccurate: missingControls.length === 0,
    };
}
