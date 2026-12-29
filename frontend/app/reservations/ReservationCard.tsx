'use client';

import { useReducer } from 'react';
import { ApiError, customerApi, type Reservation } from '../../lib/api';
import { formatPrice, formatStayRange } from '../../lib/format';
import { reservationCardReducer } from '../../lib/reservation-card-reducer';

export default function ReservationCard({ initialReservation }: { initialReservation: Reservation }) {
  const [{ reservation, isCanceling, error }, dispatch] = useReducer(reservationCardReducer, {
    reservation: initialReservation,
    isCanceling: false,
    error: null,
  });

  async function cancel() {
    dispatch({ type: 'cancelStarted' });
    try {
      dispatch({ type: 'cancelSucceeded', reservation: await customerApi.cancelReservation(reservation.reservationId) });
    } catch (requestError) {
      dispatch({ type: 'cancelFailed', error: requestError instanceof ApiError ? requestError.message : 'Could not cancel this reservation.' });
    }
  }

  const canCancel = ['pending', 'paid'].includes(reservation.status);
  return (
    <article className="reservation-card">
      <div className="reservation-card__header">
        <div><p className="eyebrow">Your stay</p><h2>{formatStayRange(reservation.startDate, reservation.endDate)}</h2></div>
        <span className={`status-pill status-pill--${reservation.status}`}>{reservation.status}</span>
      </div>
      <dl className="reservation-details">
        <div><dt>Total</dt><dd className="reservation-details__total">{formatPrice(reservation.totalPrice)}</dd></div>
        <div><dt>Rooms</dt><dd>{reservation.roomCount}</dd></div>
        <div><dt>Reference</dt><dd className="reservation-card__reference">{reservation.reservationId}</dd></div>
      </dl>
      {canCancel && <button className="button-secondary" type="button" onClick={cancel} disabled={isCanceling}>{isCanceling ? 'Canceling...' : 'Cancel reservation'}</button>}
      {error && <p className="booking-error" role="alert">{error}</p>}
    </article>
  );
}
