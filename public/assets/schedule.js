document.querySelectorAll('.schedule-form').forEach((form) => {
    const start = form.querySelector('[name="scheduled_start"]');
    const end = form.querySelector('[name="scheduled_end"]');
    const duration = Number(form.dataset.durationMinutes) || 60;
    let endChanged = false;

    const localValue = (date) => {
        const pad = (value) => String(value).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:00`;
    };
    const asDate = (value) => new Date(value.length === 16 ? `${value}:00` : value);
    const updateEnd = () => {
        if (endChanged || !start.value) return;
        const date = asDate(start.value);
        if (!Number.isNaN(date.getTime())) {
            date.setMinutes(date.getMinutes() + duration);
            end.value = localValue(date);
        }
    };
    end.addEventListener('input', () => { endChanged = true; });
    start.addEventListener('input', updateEnd);
    form.querySelectorAll('[data-date-offset]').forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
            if (!start.value) return;
            const date = new Date();
            const selected = asDate(start.value);
            date.setHours(selected.getHours(), selected.getMinutes(), 0, 0);
            date.setDate(date.getDate() + Number(button.dataset.dateOffset));
            start.value = localValue(date);
            start.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
});
