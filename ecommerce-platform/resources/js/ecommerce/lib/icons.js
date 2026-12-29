/**
 * Line icons (24×24, stroke) used for departments and product art.
 * Product metadata carries an icon key; departments map by slug.
 */
export const ICONS = {
    leaf: 'M5 19c0-8 5-13 14-14-1 9-6 14-14 14Zm0 0 7-7',
    fish: 'M3 12c3-4 7-5 11-4l4-3v14l-4-3c-4 1-8 0-11-4Zm11-1h.01',
    milk: 'M8 3h8M9 3v3l-2 3v12h10V9l-2-3V3M7 13h10',
    pot: 'M4 10h16v3a6 6 0 0 1-6 6h-4a6 6 0 0 1-6-6v-3Zm-2 0h2m16 0h2M9 6c0-1 1-1 1-2m4 2c0-1 1-1 1-2',
    cup: 'M5 8h12v5a5 5 0 0 1-5 5h-2a5 5 0 0 1-5-5V8Zm12 1h2a2 2 0 0 1 0 4h-2M8 4v2m3-2v2m3-2v2',
    bread: 'M5 11a4 4 0 0 1 2-7h10a4 4 0 0 1 2 7v8H5v-8Z',
    drop: 'M12 3c3 4 6 7 6 11a6 6 0 0 1-12 0c0-4 3-7 6-11Z',
    sparkle: 'M12 3v4m0 10v4M3 12h4m10 0h4M6 6l2.5 2.5m7 7L18 18M6 18l2.5-2.5m7-7L18 6',
    baby: 'M12 4a4 4 0 1 1 0 8 4 4 0 0 1 0-8Zm-6 17a6 6 0 0 1 12 0M10 8h.01M14 8h.01',
    plug: 'M9 3v5m6-5v5M6 8h12v3a6 6 0 0 1-12 0V8Zm6 9v4',
    basket: 'M3 9h18l-2 11H5L3 9Zm5 0 4-6 4 6M9 13v4m6-4v4',
    search: 'M11 4a7 7 0 1 1 0 14 7 7 0 0 1 0-14Zm9 16-4-4',
    cart: 'M3 4h2l2.4 11h10.2L20 7H6.2M9 20h.01M17 20h.01',
    user: 'M12 4a4 4 0 1 1 0 8 4 4 0 0 1 0-8ZM4 21a8 8 0 0 1 16 0',
    menu: 'M4 6h16M4 12h16M4 18h16',
    close: 'M6 6l12 12M18 6 6 18',
    plus: 'M12 5v14M5 12h14',
    minus: 'M5 12h14',
    trash: 'M4 7h16M9 7V4h6v3m-8 0 1 13h8l1-13',
    truck: 'M3 6h11v10H3V6Zm11 4h4l3 3v3h-7v-6ZM7 19a2 2 0 1 0 0-.01M17 19a2 2 0 1 0 0-.01',
    bolt: 'M13 3 5 14h6l-1 7 8-11h-6l1-7Z',
    chevron: 'M9 6l6 6-6 6',
    check: 'M5 12l5 5L20 7',
    tag: 'M3 12V4h8l10 10-8 8L3 12Zm5-4h.01',
    star: 'M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9L12 3Z',
    shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3Z',
    clock: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18Zm0 4v5l3 2',
    grid: 'M4 4h7v7H4V4Zm9 0h7v7h-7V4ZM4 13h7v7H4v-7Zm9 0h7v7h-7v-7Z',
};

export const DEPARTMENT_ICONS = {
    'fruits-vegetables': 'leaf',
    'meat-fish': 'fish',
    'dairy-eggs': 'milk',
    'cooking-essentials': 'pot',
    'snacks-beverages': 'cup',
    bakery: 'bread',
    'personal-care': 'drop',
    'home-cleaning': 'sparkle',
    'baby-care': 'baby',
    electronics: 'plug',
};

/** Soft background and ink colours per icon, for product art and tiles. */
export const ICON_TINTS = {
    leaf: ['#e6f4ea', '#1f7a3f'],
    fish: ['#e3f1f8', '#1d6a91'],
    milk: ['#eef3fb', '#3b5b98'],
    pot: ['#fdf0e1', '#a4561a'],
    cup: ['#f6ebe4', '#7b4a2e'],
    bread: ['#fbf1dc', '#9a6a12'],
    drop: ['#e6f6f4', '#17786f'],
    sparkle: ['#f0ecfa', '#5b46a6'],
    baby: ['#fdeef2', '#a33d62'],
    plug: ['#eceff3', '#3d4a5c'],
    basket: ['#eef5e9', '#3f6b2a'],
};

export function departmentIcon(slug) {
    return DEPARTMENT_ICONS[slug] || 'basket';
}

export function tint(icon) {
    return ICON_TINTS[icon] || ICON_TINTS.basket;
}
