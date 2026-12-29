/** Money in Bangladeshi taka, e.g. "৳1,250" or "৳89.50". */
export function money(value, currency = 'BDT') {
    const amount = Number(value ?? 0);
    const symbol = currency === 'BDT' ? '৳' : `${currency} `;
    const hasPaisa = Math.round(amount * 100) % 100 !== 0;

    return symbol + amount.toLocaleString('en-GB', {
        minimumFractionDigits: hasPaisa ? 2 : 0,
        maximumFractionDigits: 2,
    });
}

export function date(value) {
    if (!value) return '';
    return new Date(value).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
}

/** The message to show for a failed API call. */
export function errorMessage(error, fallback = 'Something went wrong. Please try again.') {
    const data = error?.response?.data;
    if (data?.errors) {
        const first = Object.values(data.errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    return data?.message || fallback;
}
