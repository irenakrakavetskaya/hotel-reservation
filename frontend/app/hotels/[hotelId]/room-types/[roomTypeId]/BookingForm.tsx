'use client';

import Link from 'next/link';
import { useId, useReducer, useState } from 'react';
import AuthModal from '../../../../../components/AuthModal';
import ErrorSummary from '../../../../../components/ErrorSummary';
import { formatPrice, formatStayDate, formatStayRange } from '../../../../../lib/format';
import { clearReservationKey, getOrCreateReservationKey } from '../../../../../lib/reservation-key';
import { bookingReducer, type BookingState } from '../../../../../lib/booking-reducer';
import { ApiError, customerApi, hotelApi, type Availability, type RoomType, type Hotel } from '../../../../../lib/api';

type BookingFormProps = {
  hotel: Hotel;
  roomType: RoomType;
  isSignedIn: boolean;
  initialStartDate?: string;
  initialEndDate?: string;
  initialRoomCount?: number;
  initialAvailability?: Availability | null;
};

function dateAfter(days: number): string {
  const date = new Date();
  date.setDate(date.getDate() + days);
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

type Field = 'startDate' | 'endDate' | 'roomCount';

const FIELDS: Field[] = ['startDate', 'endDate', 'roomCount'];

function validateStay(startDate: string, endDate: string, roomCount: number): Partial<Record<Field, string>> {
  const errors: Partial<Record<Field, string>> = {};
  if (!startDate) errors.startDate = 'Select a check-in date.';
  else if (startDate < dateAfter(0)) errors.startDate = 'Check-in cannot be in the past.';
  if (!endDate) errors.endDate = 'Select a check-out date.';
  else if (startDate && endDate <= startDate) errors.endDate = 'Check-out must be after check-in.';
  if (!Number.isInteger(roomCount) || roomCount < 1) errors.roomCount = 'Enter at least 1 room.';
  return errors;
}

export default function BookingForm({ hotel, roomType, isSignedIn, initialStartDate, initialEndDate, initialRoomCount, initialAvailability }: BookingFormProps) {
  const [state, dispatch] = useReducer(bookingReducer, {
    startDate: initialStartDate ?? dateAfter(7),
    endDate: initialEndDate ?? dateAfter(9),
    roomCount: initialRoomCount ?? 1,
    availability: initialAvailability ?? null,
    reservation: null,
    pending: null,
    error: null,
    isAuthOpen: false,
    paymentExpired: false,
  });
  const { startDate, endDate, roomCount, availability, reservation, pending, error, isAuthOpen, paymentExpired } = state;
  const isChecking = pending === 'checking';
  const isBooking = pending === 'booking';
  const isPaying = pending === 'paying';
  const isCanceling = pending === 'canceling';

  const id = useId();
  const [touched, setTouched] = useState<Partial<Record<Field, boolean>>>({});
  const [summaryAttempt, setSummaryAttempt] = useState(0);
  const allErrors = validateStay(startDate, endDate, roomCount);
  const fieldId = (field: Field) => `${id}-${field}`;
  const fieldError = (field: Field) => (touched[field] ? allErrors[field] : undefined);
  const summaryErrors = FIELDS.flatMap((field) => {
    const message = fieldError(field);
    return message ? [{ fieldId: fieldId(field), message }] : [];
  });
  const fieldRole = summaryAttempt > 0 && summaryErrors.length > 0 ? undefined : 'alert';

  function fieldProps(field: Field) {
    const invalid = Boolean(fieldError(field));
    return {
      id: fieldId(field),
      'aria-invalid': invalid || undefined,
      'aria-describedby': invalid ? `${fieldId(field)}-error` : undefined,
      onBlur: () => setTouched((current) => ({ ...current, [field]: true })),
    };
  }

  function errorText(field: Field) {
    const message = fieldError(field);
    return message && <span className="field-error" id={`${fieldId(field)}-error`} role={fieldRole}>{message}</span>;
  }

  async function checkAvailability(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setTouched({ startDate: true, endDate: true, roomCount: true });
    const invalid = FIELDS.filter((field) => allErrors[field]);
    if (invalid.length > 1) { setSummaryAttempt((n) => n + 1); return; }
    setSummaryAttempt(0);
    if (invalid.length === 1) { document.getElementById(fieldId(invalid[0]))?.focus(); return; }
    dispatch({ type: 'request', pending: 'checking' });

    try {
      const result = await hotelApi.availability(hotel.id, roomType.id, startDate, endDate, roomCount);
      const error = result.canBook ? null : `Only ${result.minAvailableRooms} room${result.minAvailableRooms === 1 ? '' : 's'} available for these dates.`;
      dispatch({ type: 'availabilityLoaded', availability: result, error });
    } catch (requestError) {
      dispatch({ type: 'availabilityFailed', error: messageForError(requestError) });
    }
  }

  async function createReservation() {
    if (!availability || !availability.canBook) return;
    // One persisted ID per stay: a retry (even after a reload) reuses it, so the POST stays idempotent.
    const stay = { hotelId: hotel.id, roomTypeId: roomType.id, startDate, endDate, roomCount };
    const reservationId = getOrCreateReservationKey(stay);
    dispatch({ type: 'request', pending: 'booking' });

    try {
      const result = await customerApi.createReservation({
        reservationID: reservationId,
        hotelID: hotel.id,
        roomTypeID: roomType.id,
        startDate,
        endDate,
        roomCount,
      });
      clearReservationKey(stay);
      dispatch({ type: 'reservationUpdated', reservation: result });
    } catch (requestError) {
      if (requestError instanceof ApiError && requestError.isConflict) clearReservationKey(stay);
      dispatch({ type: 'failed', error: messageForError(requestError), requireAuth: requestError instanceof ApiError && requestError.isUnauthorized });
    }
  }

  function editStay(changes: Partial<Pick<BookingState, 'startDate' | 'endDate' | 'roomCount'>>) {
    dispatch({ type: 'editStay', changes });
  }

  function bookAnother() {
    dispatch({ type: 'reset' });
  }

  async function payReservation(approved: boolean) {
    if (!reservation) return;
    dispatch({ type: 'request', pending: 'paying' });

    try {
      dispatch({ type: 'reservationUpdated', reservation: await customerApi.payReservation(reservation.reservationId, approved) });
    } catch (requestError) {
      if (requestError instanceof ApiError && requestError.code === 'reservation_expired') {
        dispatch({ type: 'paymentExpired' });
        return;
      }
      dispatch({ type: 'failed', error: messageForError(requestError) });
    }
  }

  async function cancelReservation() {
    if (!reservation || !['pending', 'paid'].includes(reservation.status)) return;
    dispatch({ type: 'request', pending: 'canceling' });

    try {
      dispatch({ type: 'reservationUpdated', reservation: await customerApi.cancelReservation(reservation.reservationId) });
    } catch (requestError) {
      dispatch({ type: 'failed', error: messageForError(requestError) });
    }
  }

  return (
    <section className="booking-panel booking-panel--flow" aria-labelledby="booking-title">
      <p className="eyebrow">Check and reserve</p>
      <h2 id="booking-title">Make this room yours.</h2>
      <form className="booking-form" onSubmit={checkAvailability} noValidate>
        {summaryAttempt > 0 && <ErrorSummary errors={summaryErrors} attempt={summaryAttempt} />}
        <label>
          Check-in
          <input {...fieldProps('startDate')} type="date" value={startDate} min={dateAfter(0)} onChange={(event) => editStay({ startDate: event.target.value })} required />
          {errorText('startDate')}
        </label>
        <label>
          Check-out
          <input {...fieldProps('endDate')} type="date" value={endDate} min={startDate} onChange={(event) => editStay({ endDate: event.target.value })} required />
          {errorText('endDate')}
        </label>
        <label>
          Rooms
          <input {...fieldProps('roomCount')} type="number" min="1" value={roomCount} onChange={(event) => editStay({ roomCount: Number(event.target.value) })} required />
          {errorText('roomCount')}
        </label>
        <button type="submit" disabled={isChecking || isBooking}>{isChecking ? 'Checking availability...' : availability ? 'Re-check availability' : 'Check availability'}</button>
      </form>
      {availability?.canBook && !reservation && (
        <div className="booking-confirmation">
          <div>
            <span className="booking-confirmation__label">Available for your stay</span>
            <span className="booking-confirmation__dates">{formatStayRange(startDate, endDate)}</span>
            <strong>{formatPrice(availability.totalPrice)}</strong>
            <span>{hotel.name} · {roomType.name}</span>
            <span>{availability.nights} night{availability.nights === 1 ? '' : 's'} · {roomCount} room{roomCount === 1 ? '' : 's'}</span>
          </div>
          {isSignedIn ? <button type="button" onClick={createReservation} disabled={isBooking}>{isBooking ? 'Booking...' : 'Book this stay'}</button> : <button className="button-link" type="button" onClick={() => dispatch({ type: 'setAuthOpen', open: true })}>Sign in to book <span aria-hidden="true">-&gt;</span></button>}
        </div>
      )}
      {availability?.canBook && !reservation && availability.days.length > 0 && (
        <details className="nightly-rates">
          <summary>Nightly rates, per room</summary>
          <table>
            <thead><tr><th scope="col">Night</th><th scope="col">Rate per room</th></tr></thead>
            <tbody>
              {availability.days.map((day) => <tr key={day.date}><th scope="row">{formatStayDate(day.date)}</th><td>{formatPrice(day.price)}</td></tr>)}
            </tbody>
          </table>
        </details>
      )}
      {reservation && (
        <div className={`booking-status booking-status--${reservation.status}`} role={reservation.status === 'rejected' ? 'alert' : 'status'}>
          <strong>{statusTitle(reservation.status)}</strong>
          <span>Confirmation ID: {reservation.reservationId}</span>
          {reservation.status === 'pending' && reservation.expiresAt && <span>Payment deadline: {new Date(reservation.expiresAt).toLocaleString()}</span>}
          {reservation.status === 'pending' && !paymentExpired && <div className="booking-actions"><button type="button" onClick={() => payReservation(true)} disabled={isPaying || isCanceling}>{isPaying ? 'Processing payment...' : 'Pay now'}</button><button className="button-secondary" type="button" onClick={() => payReservation(false)} disabled={isPaying || isCanceling}>Decline test payment</button></div>}
          {['pending', 'paid'].includes(reservation.status) && <Link href="/reservations">View my reservations</Link>}
          {(paymentExpired || ['rejected', 'canceled', 'expired'].includes(reservation.status)) && <button type="button" onClick={bookAnother}>Book another stay</button>}
          {['pending', 'paid'].includes(reservation.status) && <button className="button-secondary" type="button" onClick={cancelReservation} disabled={isPaying || isCanceling}>{isCanceling ? 'Canceling...' : 'Cancel reservation'}</button>}
        </div>
      )}
      {error && <p className="booking-error" role="alert">{error}</p>}
      <AuthModal open={isAuthOpen} onClose={() => dispatch({ type: 'setAuthOpen', open: false })} />
    </section>
  );
}

function statusTitle(status: string): string {
  return {
    pending: 'Reservation confirmed. Payment is pending.',
    paid: 'Payment successful. Reservation confirmed.',
    rejected: 'Payment was declined.',
    canceled: 'Reservation canceled.',
    expired: 'Reservation expired.',
  }[status] ?? 'Reservation updated.';
}

function messageForError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.isUnauthorized) return 'Your session has expired or you are signed out. Sign in to continue; your dates are kept.';
    if (error.code === 'reservation_id_reused') return 'Something went wrong with this booking attempt. Please try again.';
    if (error.isConflict) return 'These rooms just sold out. Re-check availability or pick other dates.';
    if (error.status === 422) return `Some booking details are not valid: ${error.message}`;
    if (error.status >= 500) return 'The booking service had a problem. Try again; retrying will not create a duplicate booking.';
    return error.message;
  }
  return 'Network problem: we could not reach the server. Try again; retrying will not create a duplicate booking.';
}
