import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ReservationCard from '../../../app/reservations/ReservationCard';
import type { Reservation } from '../../../lib/api';

describe('ReservationCard', () => {
  it('shows an expired reservation without a cancellation action', () => {
    const reservation: Reservation = {
      reservationId: 'res-1', hotelID: 1, roomTypeID: 2, startDate: '2030-01-01', endDate: '2030-01-02',
      roomCount: 1, status: 'expired', totalPrice: 10000, createdAt: '', updatedAt: '', expiresAt: '2029-12-01T10:00:00+00:00',
    };
    render(<ReservationCard initialReservation={reservation} />);
    expect(screen.getByText('expired')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cancel reservation' })).not.toBeInTheDocument();
  });
});
