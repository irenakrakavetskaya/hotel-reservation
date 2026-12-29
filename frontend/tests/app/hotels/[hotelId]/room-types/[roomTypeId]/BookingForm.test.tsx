import { render, screen, waitFor, within } from '@testing-library/react';
import { formatStayDate, formatStayRange } from '../../../../../../lib/format';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, type Availability, type Hotel, type Reservation, type RoomType } from '../../../../../../lib/api';
import BookingForm from '../../../../../../app/hotels/[hotelId]/room-types/[roomTypeId]/BookingForm';

const api = vi.hoisted(() => ({ availability: vi.fn(), createReservation: vi.fn(), payReservation: vi.fn(), cancelReservation: vi.fn() }));

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), refresh: vi.fn() }) }));
vi.mock('../../../../../../lib/api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../../../../../lib/api')>()),
  hotelApi: { availability: api.availability },
  customerApi: { createReservation: api.createReservation, payReservation: api.payReservation, cancelReservation: api.cancelReservation },
}));

const hotel = { id: 3, name: 'Northline House' } as Hotel;
const roomType = { id: 2, name: 'Deluxe King', maxOccupancy: 4 } as RoomType;
const available = { canBook: true, nights: 3, totalPrice: 48195, minAvailableRooms: 6, days: [] } as unknown as Availability;

function dateAfter(days: number): string {
  const date = new Date();
  date.setDate(date.getDate() + days);
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

const startDate = dateAfter(7);
const endDate = dateAfter(10);

function reservation(status: string, id = 'res-1'): Reservation {
  return { reservationId: id, status } as Reservation;
}

function renderForm(props: Partial<React.ComponentProps<typeof BookingForm>> = {}) {
  return render(
    <BookingForm hotel={hotel} roomType={roomType} isSignedIn initialStartDate={startDate} initialEndDate={endDate} initialRoomCount={1} initialAvailability={available} {...props} />,
  );
}

const book = () => screen.getByRole('button', { name: 'Book this stay' });

beforeEach(() => {
  window.sessionStorage.clear();
  Object.values(api).forEach((mock) => mock.mockReset());
});

describe('BookingForm', () => {
  it('enables "Book this stay" immediately for preloaded availability and shows the summary', () => {
    renderForm();
    expect(book()).toBeEnabled();
    expect(screen.getByText('$481.95')).toBeInTheDocument();
    expect(screen.getByText(/Northline House · Deluxe King/)).toBeInTheDocument();
    expect(screen.getByText(formatStayRange(startDate, endDate))).toBeInTheDocument();
    expect(screen.getByText('3 nights · 1 room')).toBeInTheDocument();
  });

  it('lists the per-room nightly rates behind the total', () => {
    renderForm({ initialAvailability: { ...available, days: [{ date: startDate, price: 16065 }] } as Availability });
    const table = screen.getByRole('table', { hidden: true });
    expect(within(table).getByRole('row', { name: `${formatStayDate(startDate)} $160.65`, hidden: true })).toBeInTheDocument();
  });

  it('summarises several invalid fields, focuses the summary and does not check availability', async () => {
    renderForm({ initialAvailability: null });
    await userEvent.clear(screen.getByLabelText(/Check-in/));
    await userEvent.clear(screen.getByLabelText(/Check-out/));
    await userEvent.click(screen.getByRole('button', { name: 'Check availability' }));

    const summary = screen.getByRole('alert');
    expect(summary).toHaveFocus();
    await userEvent.click(within(summary).getByRole('link', { name: 'Select a check-out date.' }));
    expect(screen.getByLabelText(/Check-out/)).toHaveFocus();
    expect(api.availability).not.toHaveBeenCalled();

    // Fixing everything removes the summary; a new error while typing must not steal focus.
    await userEvent.type(screen.getByLabelText(/Check-in/), startDate);
    await userEvent.type(screen.getByLabelText(/Check-out/), endDate);
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    await userEvent.clear(screen.getByLabelText(/Check-out/));
    expect(screen.getByLabelText(/Check-out/)).toHaveFocus();
  });

  it('allows today as the earliest check-in', () => {
    renderForm();
    const min = (screen.getByLabelText(/Check-in/) as HTMLInputElement).min;
    expect(min).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    expect(min).toBe(new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10));
  });

  it('posts the reservation and shows the pending state', async () => {
    api.createReservation.mockResolvedValue(reservation('pending'));
    renderForm();
    await userEvent.click(book());

    expect(await screen.findByText('Reservation confirmed. Payment is pending.')).toBeInTheDocument();
    const [input] = api.createReservation.mock.calls[0];
    expect(input).toMatchObject({ hotelID: 3, roomTypeID: 2, startDate, endDate, roomCount: 1 });
    expect(input.reservationID).toMatch(/^[0-9a-f-]{36}$/);
    expect(screen.getByRole('link', { name: 'View my reservations' })).toHaveAttribute('href', '/reservations');
  });

  it('reuses the same reservationID when retrying after a network failure', async () => {
    api.createReservation.mockRejectedValueOnce(new TypeError('offline')).mockResolvedValueOnce(reservation('pending'));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText(/Network problem/)).toBeInTheDocument();
    await userEvent.click(book());
    await screen.findByText('Reservation confirmed. Payment is pending.');

    const ids = api.createReservation.mock.calls.map(([input]) => input.reservationID);
    expect(ids[0]).toBe(ids[1]);
  });

  it('reuses the reservationID after a reload when the committed request lost its response', async () => {
    api.createReservation.mockRejectedValueOnce(new TypeError('offline')).mockResolvedValueOnce(reservation('pending'));
    const first = renderForm();
    await userEvent.click(book());
    expect(await screen.findByText(/Network problem/)).toBeInTheDocument();

    // Reload: the component remounts with fresh state, storage survives.
    first.unmount();
    renderForm();
    await userEvent.click(book());
    await screen.findByText('Reservation confirmed. Payment is pending.');

    const ids = api.createReservation.mock.calls.map(([input]) => input.reservationID);
    expect(ids[0]).toBe(ids[1]);
  });

  it('uses a fresh reservationID for the same stay after the previous booking completed', async () => {
    api.createReservation.mockResolvedValue(reservation('pending'));
    const first = renderForm();
    await userEvent.click(book());
    await screen.findByText('Reservation confirmed. Payment is pending.');
    first.unmount();

    renderForm();
    await userEvent.click(book());
    await waitFor(() => expect(api.createReservation).toHaveBeenCalledTimes(2));

    const ids = api.createReservation.mock.calls.map(([input]) => input.reservationID);
    expect(ids[0]).not.toBe(ids[1]);
  });

  it('generates a new reservationID after the dates change and availability is re-checked', async () => {
    api.createReservation.mockRejectedValue(new TypeError('offline'));
    api.availability.mockResolvedValue(available);
    renderForm();
    await userEvent.click(book());
    await screen.findByText(/Network problem/);

    const end = screen.getByLabelText(/Check-out/);
    await userEvent.clear(end);
    const changedEndDate = dateAfter(11);
    await userEvent.type(end, changedEndDate);
    expect(screen.queryByRole('button', { name: 'Book this stay' })).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Check availability' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Book this stay' }));

    const ids = api.createReservation.mock.calls.map(([input]) => input.reservationID);
    expect(ids).toHaveLength(2);
    expect(ids[0]).not.toBe(ids[1]);
  });

  it('does not cap the room count at the guest occupancy of the room type', async () => {
    const small = { ...roomType, maxOccupancy: 2 } as RoomType;
    api.availability.mockResolvedValue(available);
    api.createReservation.mockResolvedValue(reservation('pending'));
    renderForm({ roomType: small });

    const rooms = screen.getByLabelText(/Rooms/) as HTMLInputElement;
    expect(rooms).not.toHaveAttribute('max');
    await userEvent.clear(rooms);
    await userEvent.type(rooms, '3');
    await userEvent.click(screen.getByRole('button', { name: 'Check availability' }));
    expect(api.availability).toHaveBeenCalledWith(3, 2, startDate, endDate, 3);

    await userEvent.click(await screen.findByRole('button', { name: 'Book this stay' }));
    await screen.findByText('Reservation confirmed. Payment is pending.');
    expect(api.createReservation.mock.calls[0][0]).toMatchObject({ roomCount: 3 });
  });

  it('shows a sold-out message on 409', async () => {
    api.createReservation.mockRejectedValue(new ApiError(409, 'Not enough inventory', null));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText(/These rooms just sold out/)).toBeInTheDocument();
  });

  it('distinguishes a reused reservation ID and uses a new ID after the conflict', async () => {
    api.createReservation.mockRejectedValueOnce(new ApiError(409, 'Conflict', { code: 'reservation_id_reused' })).mockResolvedValueOnce(reservation('pending'));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText('Something went wrong with this booking attempt. Please try again.')).toBeInTheDocument();
    await userEvent.click(book());
    await screen.findByText('Reservation confirmed. Payment is pending.');
    expect(api.createReservation.mock.calls[0][0].reservationID).not.toBe(api.createReservation.mock.calls[1][0].reservationID);
  });

  it('opens the sign-in modal on 401 and keeps the dates', async () => {
    api.createReservation.mockRejectedValue(new ApiError(401, 'JWT Token not found', null));
    renderForm();
    await userEvent.click(book());

    expect(await screen.findByText(/session has expired/)).toBeInTheDocument();
    expect(screen.getByRole('dialog')).toHaveAttribute('open');
    expect(screen.getByLabelText(/Check-in/)).toHaveValue(startDate);
  });

  it.each([
    [422, /not valid: Bad dates/],
    [500, /booking service had a problem/],
  ])('maps status %i to a clear message', async (status, message) => {
    api.createReservation.mockRejectedValue(new ApiError(status, 'Bad dates', null));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText(message)).toBeInTheDocument();
  });

  it('asks signed-out users to sign in instead of booking', async () => {
    renderForm({ isSignedIn: false });
    expect(screen.queryByRole('button', { name: 'Book this stay' })).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Sign in to book/ }));
    expect(screen.getByRole('dialog')).toHaveAttribute('open');
  });

  it('shows the sold-out count when availability says it cannot be booked', async () => {
    api.availability.mockResolvedValue({ canBook: false, minAvailableRooms: 1 } as Availability);
    renderForm({ initialAvailability: null });
    await userEvent.click(screen.getByRole('button', { name: 'Check availability' }));
    expect(await screen.findByText('Only 1 room available for these dates.')).toBeInTheDocument();
  });

  it('pays, then cancels a reservation', async () => {
    api.createReservation.mockResolvedValue(reservation('pending'));
    api.payReservation.mockResolvedValue(reservation('paid'));
    api.cancelReservation.mockResolvedValue(reservation('canceled'));
    renderForm();
    await userEvent.click(book());
    await userEvent.click(await screen.findByRole('button', { name: 'Pay now' }));
    expect(await screen.findByText('Payment successful. Reservation confirmed.')).toBeInTheDocument();
    expect(api.payReservation).toHaveBeenCalledWith('res-1', true);

    await userEvent.click(screen.getByRole('button', { name: 'Cancel reservation' }));
    expect(await screen.findByText('Reservation canceled.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Book another stay' }));
    await waitFor(() => expect(screen.queryByText('Reservation canceled.')).not.toBeInTheDocument());
  });

  it('shows a declined payment as an alert with "Book another stay"', async () => {
    api.createReservation.mockResolvedValue(reservation('pending'));
    api.payReservation.mockResolvedValue(reservation('rejected'));
    renderForm();
    await userEvent.click(book());
    await userEvent.click(await screen.findByRole('button', { name: 'Decline test payment' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Payment was declined.');
    expect(screen.getByRole('button', { name: 'Book another stay' })).toBeInTheDocument();
  });

  it('handles an overdue payment without presenting the pending reservation as settled', async () => {
    api.createReservation.mockResolvedValue({ ...reservation('pending'), expiresAt: '2027-01-01T10:00:00+00:00' });
    api.payReservation.mockRejectedValue(new ApiError(409, 'Expired', { code: 'reservation_expired' }));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText(/Payment deadline:/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Pay now' }));
    expect(await screen.findByText('The payment deadline has passed. Book another stay.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Pay now' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Book another stay' })).toBeInTheDocument();
    expect(screen.getByText('Reservation confirmed. Payment is pending.')).toBeInTheDocument();
  });

  it('offers another stay for an expired idempotent result', async () => {
    api.createReservation.mockResolvedValue(reservation('expired'));
    renderForm();
    await userEvent.click(book());
    expect(await screen.findByText('Reservation expired.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cancel reservation' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Book another stay' })).toBeInTheDocument();
  });
});
