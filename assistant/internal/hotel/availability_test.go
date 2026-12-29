package hotel

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestStayNights(t *testing.T) {
	now := time.Date(2027, 1, 10, 12, 0, 0, 0, time.UTC)
	if n, err := stayNights("2027-01-10", "2027-01-13", now); err != nil || n != 3 {
		t.Fatalf("got %d, %v", n, err)
	}
	for _, r := range [][2]string{{"2027-01-09", "2027-01-11"}, {"2027-01-12", "2027-01-12"}, {"2027-02-01", "2027-03-15"}, {"soon", "2027-01-12"}} {
		if _, err := stayNights(r[0], r[1], now); err == nil {
			t.Errorf("%v: expected an error", r)
		}
	}
}

func TestCheckRoundsRoomsUp(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !strings.HasSuffix(r.URL.Path, "/availability") {
			_, _ = w.Write([]byte(`{"id":2,"maxOccupancy":2}`))
			return
		}
		if r.URL.Query().Get("roomCount") != "3" {
			t.Errorf("roomCount = %s", r.URL.Query().Get("roomCount"))
		}
		_, _ = w.Write([]byte(`{"canBook":true,"totalPrice":12345}`))
	}))
	defer srv.Close()

	day := time.Now().UTC().AddDate(0, 0, 7)
	got, err := (&Client{base: srv.URL, http: srv.Client()}).check(context.Background(), availabilityParams{
		HotelID: 1, RoomTypeID: 2, Guests: 5,
		StartDate: day.Format(time.DateOnly), EndDate: day.AddDate(0, 0, 1).Format(time.DateOnly),
	})
	if err != nil || got.Rooms != 3 || got.TotalPrice != "123.45 USD" {
		t.Fatalf("got %+v, %v", got, err)
	}
}

func TestCheckReturnsSoldOutAvailability(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, "/availability") {
			_, _ = w.Write([]byte(`{"canBook":false}`))
			return
		}
		_, _ = w.Write([]byte(`{"id":2,"maxOccupancy":2}`))
	}))
	defer srv.Close()

	start := time.Now().UTC().AddDate(0, 0, 7)
	got, err := (&Client{base: srv.URL, http: srv.Client()}).check(context.Background(), availabilityParams{
		HotelID: 1, RoomTypeID: 2, Guests: 2,
		StartDate: start.Format(time.DateOnly), EndDate: start.AddDate(0, 0, 1).Format(time.DateOnly),
	})
	if err != nil || got.CanBook {
		t.Fatalf("got %+v, %v; expected a sold-out result", got, err)
	}
}

func TestCheckRejectsRoomTypeFromAnotherHotel(t *testing.T) {
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		http.NotFound(w, r)
	}))
	defer srv.Close()

	start := time.Now().UTC().AddDate(0, 0, 7)
	_, err := (&Client{base: srv.URL, http: srv.Client()}).check(context.Background(), availabilityParams{
		HotelID: 1, RoomTypeID: 2, Guests: 2,
		StartDate: start.Format(time.DateOnly), EndDate: start.AddDate(0, 0, 1).Format(time.DateOnly),
	})
	if err == nil || requests != 1 {
		t.Fatalf("got error %v after %d requests; expected room type lookup to fail before availability", err, requests)
	}
}
