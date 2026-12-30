/**
 * Převede text na bezpečný obsah HTML i hodnotu atributu v uvozovkách.
 * Každý údaj od uživatele vkládaný do innerHTML musí projít touto funkcí.
 */
export function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}
