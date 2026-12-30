/** The dashboard leaderboard: shows only the members whose role is of the chosen kind. */
export function initializeLeaderboard(signal) {
    const board = document.querySelector('[data-leaderboard]');
    if (!board) return;

    const buttons = [...board.querySelectorAll('[data-leaderboard-kind]')];
    const rows = [...board.querySelectorAll('tr[data-kind]')];
    const none = board.querySelector('[data-leaderboard-none]');
    buttons.forEach(button => button.addEventListener('click', () => {
        const kind = button.dataset.leaderboardKind;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        rows.forEach(row => { row.hidden = kind !== '' && row.dataset.kind !== kind; });
        none.hidden = rows.some(row => !row.hidden);
    }, { signal }));
}
