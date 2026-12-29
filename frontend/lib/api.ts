import type { components } from './openapi';

export type Hotel = {
  id: number;
  name: string;
  address: string;
  city: string;
  country: string;
  starRating: number;
  description: string | null;
  amenities: string[];
  createdAt: string;
  updatedAt: string;
};

export type RoomType = {
  id: number;
  hotelId: number;
  name: string;
  description: string | null;
  maxOccupancy: number;
  basePrice: number;
  amenities: string[];
  createdAt: string;
  updatedAt: string;
};

export type RoomStatus = 'active' | 'maintenance' | 'inactive';

export type Room = {
  id: number;
  hotelId: number;
  roomTypeId: number;
  roomNumber: string;
  floor: number | null;
  status: RoomStatus;
  createdAt: string;
  updatedAt: string;
};

export type UserSummary = {
  id: number;
  email: string;
  roles: string[];
};

export type AvailabilityDay = {
  date: string;
  totalInventory: number;
  totalReserved: number;
  availableRooms: number;
  price: number | null;
};

export type Availability = {
  hotelID: number;
  roomTypeID: number;
  startDate: string;
  endDate: string;
  roomCount: number;
  nights: number;
  canBook: boolean;
  totalPrice: number | null;
  minAvailableRooms: number;
  days: AvailabilityDay[];
};

export type Reservation = {
  reservationId: string;
  hotelID: number;
  roomTypeID: number;
  startDate: string;
  endDate: string;
  roomCount: number;
  status: string;
  totalPrice: number;
  createdAt: string;
  updatedAt: string;
  expiresAt: string | null;
};

export type ReservationReport = {
  id: string;
  from: string;
  to: string;
  status: 'pending' | 'processing' | 'done' | 'failed';
  error: string | null;
  createdAt: string;
  finishedAt: string | null;
};

export type AssistantReply = components['schemas']['AssistantResponse'];

export type AuthUser = {
  id: number;
  email: string;
  roles: string[];
};

export type AuthResponse = {
  token: string;
  user?: AuthUser;
};

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    public readonly details: unknown = null
  ) {
    super(message);
    this.name = 'ApiError';
  }

  get isUnauthorized(): boolean {
    return this.status === 401;
  }

  get isConflict(): boolean {
    return this.status === 409;
  }

  get code(): string | null {
    return typeof this.details === 'object' && this.details !== null && 'code' in this.details && typeof this.details.code === 'string'
      ? this.details.code
      : null;
  }
}

type ApiFetchOptions = Omit<RequestInit, 'headers'> & {
  token?: string | null;
  baseUrl?: string;
  headers?: HeadersInit;
};

export function apiBaseUrl(): string {
  return process.env.API_SERVER_URL ?? process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8090/v1';
}

async function responseMessage(response: Response): Promise<{ message: string; details: unknown }> {
  const contentType = response.headers.get('content-type') ?? '';
  if (!contentType.toLowerCase().includes('json')) {
    return { message: response.statusText || 'The API request failed.', details: null };
  }

  const payload: unknown = await response.json();
  if (typeof payload === 'object' && payload !== null && 'message' in payload && typeof payload.message === 'string') {
    return { message: payload.message, details: payload };
  }
  if (typeof payload === 'object' && payload !== null && 'detail' in payload && typeof payload.detail === 'string') {
    return { message: payload.detail, details: payload };
  }
  if (typeof payload === 'object' && payload !== null && 'error' in payload && typeof payload.error === 'string') {
    return { message: payload.error, details: payload };
  }

  return { message: response.statusText || 'The API request failed.', details: payload };
}

export async function apiFetch<T>(path: string, options: ApiFetchOptions = {}): Promise<T> {
  const headers = new Headers(options.headers);
  headers.set('Accept', 'application/json');
  if (options.body && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }
  if (options.token) {
    headers.set('Authorization', `Bearer ${options.token}`);
  }

  const response = await fetch(`${options.baseUrl ?? apiBaseUrl()}${path}`, {
    ...options,
    headers,
  });

  if (!response.ok) {
    const { message, details } = await responseMessage(response);
    throw new ApiError(response.status, message, details);
  }

  if (response.status === 204) {
    return undefined as T;
  }

  return response.json() as Promise<T>;
}

export const hotelApi = {
  list(token?: string | null) {
    return apiFetch<Hotel[]>('/hotels', { token, next: { revalidate: 60 } });
  },
  get(hotelId: number, token?: string | null) {
    return apiFetch<Hotel>(`/hotels/${hotelId}`, { token, next: { revalidate: 60 } });
  },
  listRoomTypes(hotelId: number, token?: string | null) {
    return apiFetch<RoomType[]>(`/hotels/${hotelId}/room-types`, { token, next: { revalidate: 60 } });
  },
  getRoomType(hotelId: number, roomTypeId: number, token?: string | null) {
    return apiFetch<RoomType>(`/hotels/${hotelId}/room-types/${roomTypeId}`, { token, next: { revalidate: 60 } });
  },
  availability(hotelId: number, roomTypeId: number, startDate: string, endDate: string, roomCount: number) {
    const query = new URLSearchParams({ startDate, endDate, roomCount: String(roomCount) });
    return apiFetch<Availability>(`/hotels/${hotelId}/room-types/${roomTypeId}/availability?${query}`, {
      cache: 'no-store',
    });
  },
  listReservations(token?: string | null) {
    return apiFetch<Reservation[]>('/reservations', { token, cache: 'no-store' });
  },
};

// Browser-side calls go through the same-origin proxy (app/api/customer), which
// attaches the HttpOnly session cookie's token server-side.
const CUSTOMER_PROXY = '/api/customer';

export const customerApi = {
  assistantReply(conversationId: string, message: string) {
    return apiFetch<AssistantReply>('/assistant', {
      baseUrl: CUSTOMER_PROXY,
      method: 'POST',
      body: JSON.stringify({ conversationId, message }),
    });
  },
  createReservation(input: {
    reservationID: string;
    hotelID: number;
    roomTypeID: number;
    startDate: string;
    endDate: string;
    roomCount: number;
  }) {
    return apiFetch<Reservation>('/reservations', {
      baseUrl: CUSTOMER_PROXY,
      method: 'POST',
      body: JSON.stringify(input),
    });
  },
  payReservation(reservationId: string, approved: boolean) {
    return apiFetch<Reservation>('/payments', {
      baseUrl: CUSTOMER_PROXY,
      method: 'POST',
      body: JSON.stringify({ reservationID: reservationId, approved }),
    });
  },
  cancelReservation(reservationId: string) {
    return apiFetch<Reservation>(`/reservations/${reservationId}`, {
      baseUrl: CUSTOMER_PROXY,
      method: 'DELETE',
    });
  },
};

const ADMIN_PROXY = '/api/admin';

export const adminReportApi = {
  list() {
    return apiFetch<ReservationReport[]>('/admin/reports', {
      baseUrl: ADMIN_PROXY,
      cache: 'no-store',
    });
  },
  create(from: string, to: string) {
    return apiFetch<ReservationReport>('/admin/reports', {
      baseUrl: ADMIN_PROXY,
      method: 'POST',
      body: JSON.stringify({ from, to }),
    });
  },
  get(id: string) {
    return apiFetch<ReservationReport>(`/admin/reports/${id}`, {
      baseUrl: ADMIN_PROXY,
      cache: 'no-store',
    });
  },
  realtimeToken() {
    return apiFetch<{ token: string }>('/admin/realtime/token', {
      baseUrl: ADMIN_PROXY,
      cache: 'no-store',
    });
  },
};

export const authApi = {
  register(email: string, password: string, passwordConfirmation: string) {
    return apiFetch<AuthResponse>('/auth/register', {
      method: 'POST',
      body: JSON.stringify({ email, password, passwordConfirmation }),
    });
  },
  login(email: string, password: string) {
    return apiFetch<AuthResponse>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    });
  },
};
