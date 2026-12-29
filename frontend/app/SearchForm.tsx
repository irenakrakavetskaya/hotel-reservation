'use client';

import { useId, useMemo, useState, useSyncExternalStore } from 'react';
import { useRouter } from 'next/navigation';
import ErrorSummary from '../components/ErrorSummary';

export type HotelOption = { id: number; name: string; city: string };

type SearchFormProps = { hotels: HotelOption[] };

type Field = 'destination' | 'checkIn' | 'checkOut';
type FieldErrors = Partial<Record<Field, string>>;

const FIELDS: Field[] = ['destination', 'checkIn', 'checkOut'];

const MAX_SUGGESTIONS = 6;

const subscribeNever = () => () => {};
const serverToday = () => '';
const clientToday = () => localDateString(new Date());

function localDateString(date: Date): string {
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

function findHotel(hotels: HotelOption[], value: string): HotelOption | undefined {
  const needle = value.trim().toLowerCase();
  return hotels.find((hotel) => hotel.name.toLowerCase() === needle);
}

export default function SearchForm({ hotels }: SearchFormProps) {
  const router = useRouter();
  const listboxId = useId();
  const [destination, setDestination] = useState('');
  const [selectedHotel, setSelectedHotel] = useState<HotelOption | null>(null);
  const [checkInInput, setCheckIn] = useState<string | null>(null);
  const [checkOut, setCheckOut] = useState('');
  // Server snapshot is '' so markup matches during hydration; the client then reads the user's local date.
  const today = useSyncExternalStore(subscribeNever, clientToday, serverToday);
  const checkIn = checkInInput ?? today;
  const [touched, setTouched] = useState<Partial<Record<Field, boolean>>>({});
  const [summaryAttempt, setSummaryAttempt] = useState(0);
  const [isOpen, setIsOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(-1);

  const suggestions = useMemo(() => {
    const needle = destination.trim().toLowerCase();
    if (!needle) return [];
    const matches = hotels.filter((hotel) => (
      hotel.name.toLowerCase().includes(needle) || hotel.city.toLowerCase().includes(needle)
    ));
    matches.sort((a, b) => {
      const aStartsWithQuery = a.name.toLowerCase().startsWith(needle) || a.city.toLowerCase().startsWith(needle);
      const bStartsWithQuery = b.name.toLowerCase().startsWith(needle) || b.city.toLowerCase().startsWith(needle);
      return Number(!aStartsWithQuery) - Number(!bStartsWithQuery);
    });
    return matches.slice(0, MAX_SUGGESTIONS);
  }, [destination, hotels]);

  const allErrors = validate();
  const errors: FieldErrors = {};
  for (const field of FIELDS) if (touched[field]) errors[field] = allErrors[field];
  const fieldId = (field: Field) => `${listboxId}-${field}`;
  const summaryErrors = FIELDS.flatMap((field) => {
    const message = errors[field];
    return message ? [{ fieldId: fieldId(field), message }] : [];
  });
  const hasErrors = summaryErrors.length > 0;
  const fieldRole = summaryAttempt > 0 && hasErrors ? undefined : 'alert';
  const touch = (field: Field) => setTouched((current) => ({ ...current, [field]: true }));
  const showList = isOpen && suggestions.length > 0;

  function selectSuggestion(hotel: HotelOption) {
    setDestination(hotel.name);
    setSelectedHotel(hotel);
    setIsOpen(false);
    setActiveIndex(-1);
  }

  function onDestinationKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
    if (event.key === 'ArrowDown') {
      event.preventDefault();
      setIsOpen(true);
      setActiveIndex((index) => (suggestions.length === 0 ? -1 : (index + 1) % suggestions.length));
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      setActiveIndex((index) => (suggestions.length === 0 ? -1 : (index <= 0 ? suggestions.length - 1 : index - 1)));
    } else if (event.key === 'Enter' && showList && activeIndex >= 0) {
      event.preventDefault();
      selectSuggestion(suggestions[activeIndex]);
    } else if (event.key === 'Escape') {
      setIsOpen(false);
      setActiveIndex(-1);
    }
  }

  function validate(): FieldErrors {
    const next: FieldErrors = {};
    if (!destination.trim()) next.destination = 'Enter a destination.';

    if (!checkIn) next.checkIn = 'Select a check-in date.';
    else if (today && checkIn < today) next.checkIn = 'Check-in cannot be in the past.';

    if (!checkOut) next.checkOut = 'Select a check-out date.';
    else if (checkIn && checkOut <= checkIn) next.checkOut = 'Check-out must be after check-in.';

    return next;
  }

  function onSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setTouched({ destination: true, checkIn: true, checkOut: true });
    const invalid = FIELDS.filter((field) => allErrors[field]);
    if (invalid.length > 1) { setSummaryAttempt((n) => n + 1); return; }
    setSummaryAttempt(0);
    if (invalid.length === 1) { document.getElementById(fieldId(invalid[0]))?.focus(); return; }

    const query = new URLSearchParams({ checkIn, checkOut });
    const hotel = selectedHotel ?? findHotel(hotels, destination);
    if (hotel) {
      router.push(`/hotels/${hotel.id}?${query}`);
    } else {
      const city = destination.trim();
      const knownCity = hotels.find((option) => option.city.toLowerCase() === city.toLowerCase())?.city;
      query.set('city', knownCity ?? city);
      router.push(`/hotels?${query}`);
    }
  }

  return (
    <form className={hasErrors ? 'search-panel search-panel--has-errors' : 'search-panel'} onSubmit={onSubmit} noValidate>
      {summaryAttempt > 0 && <ErrorSummary errors={summaryErrors} attempt={summaryAttempt} />}
      <label className="search-field">
        Destination
        <input
          id={fieldId('destination')}
          name="destination"
          placeholder="City or hotel"
          autoComplete="off"
          role="combobox"
          aria-expanded={showList}
          aria-controls={listboxId}
          aria-autocomplete="list"
          aria-activedescendant={showList && activeIndex >= 0 ? `${listboxId}-${activeIndex}` : undefined}
          aria-invalid={errors.destination ? true : undefined}
          aria-describedby={errors.destination ? `${listboxId}-destination-error` : undefined}
          value={destination}
          onChange={(event) => {
            setDestination(event.target.value);
            setSelectedHotel(null);
            setIsOpen(true);
            setActiveIndex(-1);
          }}
          onFocus={() => setIsOpen(true)}
          onBlur={() => { setIsOpen(false); touch('destination'); }}
          onKeyDown={onDestinationKeyDown}
        />
        {showList && (
          <ul className="suggestion-list" id={listboxId} role="listbox">
            {suggestions.map((hotel, index) => (
              <li
                key={hotel.id}
                id={`${listboxId}-${index}`}
                role="option"
                aria-selected={index === activeIndex}
                className={index === activeIndex ? 'suggestion-list__item is-active' : 'suggestion-list__item'}
                // mousedown fires before the input's blur closes the list
                onMouseDown={(event) => {
                  event.preventDefault();
                  selectSuggestion(hotel);
                }}
              >
                <span>{hotel.name}</span>
                <span className="suggestion-list__location">{hotel.city}</span>
              </li>
            ))}
          </ul>
        )}
        {errors.destination && <span className="field-error" id={`${listboxId}-destination-error`} role={fieldRole}>{errors.destination}</span>}
      </label>
      <label>
        Check-in
        <input
          id={fieldId('checkIn')}
          name="checkIn"
          type="date"
          min={today || undefined}
          value={checkIn}
          aria-invalid={errors.checkIn ? true : undefined}
          aria-describedby={errors.checkIn ? `${fieldId('checkIn')}-error` : undefined}
          onChange={(event) => setCheckIn(event.target.value)}
          onBlur={() => touch('checkIn')}
        />
        {errors.checkIn && <span className="field-error" id={`${fieldId('checkIn')}-error`} role={fieldRole}>{errors.checkIn}</span>}
      </label>
      <label>
        Check-out
        <input
          id={fieldId('checkOut')}
          name="checkOut"
          type="date"
          min={checkIn || today || undefined}
          value={checkOut}
          aria-invalid={errors.checkOut ? true : undefined}
          aria-describedby={errors.checkOut ? `${fieldId('checkOut')}-error` : undefined}
          onChange={(event) => setCheckOut(event.target.value)}
          onBlur={() => touch('checkOut')}
        />
        {errors.checkOut && <span className="field-error" id={`${fieldId('checkOut')}-error`} role={fieldRole}>{errors.checkOut}</span>}
      </label>
      <button type="submit">Search stays <span aria-hidden="true">-&gt;</span></button>
    </form>
  );
}
