const priceFormat = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

// Stay dates carry no time: formatting in UTC keeps the calendar day in every time zone.
const dateFormat = new Intl.DateTimeFormat('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });

export function formatPrice(priceInCents: number | null): string {
  return priceInCents === null ? 'Price unavailable' : priceFormat.format(priceInCents / 100);
}

export function formatStayDate(value: string): string {
  const date = new Date(`${value}T00:00:00Z`);
  return Number.isNaN(date.getTime()) ? value : dateFormat.format(date);
}

export function formatStayRange(startDate: string, endDate: string): string {
  return `${formatStayDate(startDate)} → ${formatStayDate(endDate)}`;
}
