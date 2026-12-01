// Agent form (add / edit): show the fields for the chosen kind, and the team settings for an agent with sub-agents.
document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('[data-agent-form]');
    if (!form) return;

    function update() {
        const kind = (form.querySelector('input[name="agent_type"]:checked') || {}).value || 'employee';
        form.querySelectorAll('[data-show-for]').forEach(function (el) {
            el.hidden = !el.dataset.showFor.split(' ').includes(kind);
        });
        const team = form.querySelector('[data-has-team]');
        const hasTeam = team && team.checked;
        form.querySelectorAll('[data-team-only]').forEach(function (el) { el.hidden = !hasTeam; });
        form.querySelectorAll('[data-not-team]').forEach(function (el) { el.hidden = hasTeam; });
        const model = (form.querySelector('input[name="team_model"]:checked') || {}).value || 'shared';
        form.querySelectorAll('[data-shared-only]').forEach(function (el) { el.hidden = model !== 'shared'; });
    }

    form.addEventListener('change', update);
    update();
});
