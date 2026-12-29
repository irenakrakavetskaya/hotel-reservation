import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SearchForm from '../../app/SearchForm';
import HotelsPage from '../../app/hotels/page';

const router = vi.hoisted(() => ({ push: vi.fn() }));
const server = vi.hoisted(() => ({ getHotels: vi.fn() }));
vi.mock('next/navigation', () => ({ useRouter: () => router }));
vi.mock('../../lib/server-api', () => server);

const hotels = [
  { id: 1, name: 'Hotel Gamma', city: 'Paris' },
  { id: 3, name: 'Northline House', city: 'Seattle' },
  { id: 4, name: 'Morrow Bay Hotel', city: 'Morrow Bay' },
];

const destination = () => screen.getByRole('combobox');
const checkIn = () => screen.getByLabelText(/^Check-in/) as HTMLInputElement;
const checkOut = () => screen.getByLabelText(/^Check-out/) as HTMLInputElement;
const submit = () => userEvent.click(screen.getByRole('button', { name: /Search stays/ }));

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date(2026, 9, 27, 12) });
});
afterEach(() => vi.useRealTimers());

describe('SearchForm', () => {
  it('defaults check-in to the local today', () => {
    render(<SearchForm hotels={hotels} />);
    expect(checkIn()).toHaveValue('2026-10-27');
    expect(checkIn()).toHaveAttribute('min', '2026-10-27');
  });

  it('suggests hotels while typing, prefix matches first', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'ho');
    const options = screen.getAllByRole('option').map((option) => (
      Array.from(option.querySelectorAll('span'), (span) => span.textContent).join(' ')
    ));
    expect(options).toEqual(['Hotel Gamma Paris', 'Northline House Seattle', 'Morrow Bay Hotel Morrow Bay']);
  });

  it('suggests hotels by city and selects one of them', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'seattle{ArrowDown}{Enter}');
    expect(destination()).toHaveValue('Northline House');
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    await userEvent.type(checkOut(), '2026-10-30');
    await submit();
    expect(router.push).toHaveBeenCalledWith('/hotels/3?checkIn=2026-10-27&checkOut=2026-10-30');
  });

  it('selects a suggestion with the keyboard', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'north{ArrowDown}{Enter}');
    expect(destination()).toHaveValue('Northline House');
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
  });

  it('closes the suggestions on Escape', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'ho{Escape}');
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
  });

  it('requires destination and check-out', async () => {
    render(<SearchForm hotels={hotels} />);
    await submit();
    expect(screen.getByRole('alert')).toHaveFocus();
    expect(screen.getByRole('link', { name: 'Enter a destination.' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Select a check-out date.' })).toBeInTheDocument();
    expect(router.push).not.toHaveBeenCalled();
  });

  it('searches a known city with its catalogue spelling and dates', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), ' morrow bay ');
    await userEvent.type(checkOut(), '2026-10-30');
    await submit();
    expect(router.push).toHaveBeenCalledWith('/hotels?checkIn=2026-10-27&checkOut=2026-10-30&city=Morrow+Bay');
  });

  it('searches an unknown city and encodes special characters', async () => {
    render(<SearchForm hotels={[]} />);
    await userEvent.type(destination(), 'A & B');
    await userEvent.type(checkOut(), '2026-10-30');
    await submit();
    expect(router.push).toHaveBeenCalledWith('/hotels?checkIn=2026-10-27&checkOut=2026-10-30&city=A+%26+B');
  });

  it('rejects past check-in and check-out not after check-in', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'Hotel Gamma');
    await userEvent.clear(checkIn());
    await userEvent.type(checkIn(), '2026-10-01');
    await userEvent.type(checkOut(), '2026-10-01');
    await submit();
    expect(screen.getByRole('link', { name: 'Check-in cannot be in the past.' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Check-out must be after check-in.' })).toBeInTheDocument();
  });

  it('navigates to the hotel with the dates for a valid search (case-insensitive)', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'northline house');
    await userEvent.type(checkOut(), '2026-10-30');
    await submit();
    expect(router.push).toHaveBeenCalledWith('/hotels/3?checkIn=2026-10-27&checkOut=2026-10-30');
  });

  it('clears the selected hotel when the destination changes', async () => {
    render(<SearchForm hotels={hotels} />);
    await userEvent.type(destination(), 'north{ArrowDown}{Enter}');
    await userEvent.clear(destination());
    await userEvent.type(destination(), 'Paris');
    await userEvent.type(checkOut(), '2026-10-30');
    await submit();
    expect(router.push).toHaveBeenCalledWith('/hotels?checkIn=2026-10-27&checkOut=2026-10-30&city=Paris');
  });
});

describe('HotelsPage', () => {
  it('loads the requested city and carries the stay dates into hotel links', async () => {
    server.getHotels.mockResolvedValue([{ ...hotels[0], country: 'France', starRating: 3, address: '1 Rue', description: null }]);
    render(await HotelsPage({ searchParams: Promise.resolve({ city: ' Paris ', checkIn: '2026-10-27', checkOut: '2026-10-30' }) }));
    expect(server.getHotels).toHaveBeenCalledWith('Paris');
    expect(screen.getByRole('link', { name: /View hotel/ })).toHaveAttribute('href', '/hotels/1?checkIn=2026-10-27&checkOut=2026-10-30');
  });

  it('shows a city-specific empty state', async () => {
    server.getHotels.mockResolvedValue([]);
    render(await HotelsPage({ searchParams: Promise.resolve({ city: 'Nowhere' }) }));
    expect(screen.getByText('No hotels found in Nowhere.')).toBeInTheDocument();
  });

  it('loads the full catalogue without a city or stay query', async () => {
    server.getHotels.mockResolvedValue([{ ...hotels[0], country: 'France', starRating: 3, address: '1 Rue', description: null }]);
    render(await HotelsPage({ searchParams: Promise.resolve({}) }));
    expect(server.getHotels).toHaveBeenCalledWith(undefined);
    expect(screen.getByRole('link', { name: /View hotel/ })).toHaveAttribute('href', '/hotels/1');
  });
});
