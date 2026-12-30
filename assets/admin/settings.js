// The standard checkbox and form submission also work without JavaScript.
{
    const { element: { createElement, createRoot, useState }, components: { ToggleControl } } = window.wp;
    const cell = document.getElementById('wp-mem-dashboard-setting');
    const original = /** @type {HTMLInputElement} */ (cell.querySelector('input[type="checkbox"]'));
    const label = original.labels[0].textContent.trim();
    const help = cell.querySelector('.description').textContent.trim();
    const Setting = function Setting() {
        const [enabled, setEnabled] = useState(original.checked);
        return [
            createElement('input', {
                key: 'value',
                type: 'hidden',
                name: original.name,
                value: enabled ? 'workspace' : 'native',
            }),
            createElement(ToggleControl, {
                key: 'toggle',
                label,
                help,
                checked: enabled,
                onChange: setEnabled,
                __nextHasNoMarginBottom: true,
            }),
        ];
    };
    createRoot(cell).render(createElement(Setting));
}
