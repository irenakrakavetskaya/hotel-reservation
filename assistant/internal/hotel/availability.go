package hotel

import (
	"context"
	"fmt"
	"math"
	"net/url"
	"time"
)

type availability struct {
	CanBook     bool   `json:"canBook"`
	Nights      int    `json:"nights"`
	Rooms       int    `json:"rooms"`
	TotalPrice  string `json:"totalPrice,omitempty"`
	BookingPath string `json:"bookingPath"`
}

// stayNights validates the range before any API call.
func stayNights(start, end string, now time.Time) (int, error) {
	from, err1 := time.Parse(time.DateOnly, start)
	to, err2 := time.Parse(time.DateOnly, end)
	if err1 != nil || err2 != nil {
		return 0, fmt.Errorf("dates must be YYYY-MM-DD")
	}
	nights := int(math.Round(to.Sub(from).Hours() / 24))
	if start < now.UTC().Format(time.DateOnly) || nights < 1 || nights > 30 {
		return 0, fmt.Errorf("stays must start today or later and last 1 to 30 nights")
	}
	return nights, nil
}

func (a *Client) check(ctx context.Context, p availabilityParams) (availability, error) {
	var none availability
	nights, err := stayNights(p.StartDate, p.EndDate, time.Now())
	if err != nil {
		return none, err
	}
	if p.Guests < 1 || p.Guests > 20 {
		return none, fmt.Errorf("guests must be between 1 and 20")
	}
	path := fmt.Sprintf("/v1/hotels/%d/room-types/%d", p.HotelID, p.RoomTypeID)
	var room roomType
	if err := a.get(ctx, path, &room); err != nil {
		return none, err
	}
	if room.MaxOccupancy < 1 {
		return none, fmt.Errorf("room type has no capacity")
	}
	rooms := (p.Guests + room.MaxOccupancy - 1) / room.MaxOccupancy
	query := url.Values{"startDate": {p.StartDate}, "endDate": {p.EndDate}, "roomCount": {fmt.Sprint(rooms)}}
	var result struct {
		CanBook    bool `json:"canBook"`
		TotalPrice *int `json:"totalPrice"`
	}
	if err := a.get(ctx, path+"/availability?"+query.Encode(), &result); err != nil {
		return none, err
	}
	out := availability{
		CanBook:     result.CanBook,
		Nights:      nights,
		Rooms:       rooms,
		BookingPath: fmt.Sprintf("/hotels/%d/room-types/%d", p.HotelID, p.RoomTypeID),
	}
	if result.TotalPrice != nil {
		out.TotalPrice = fmt.Sprintf("%d.%02d USD", *result.TotalPrice/100, *result.TotalPrice%100)
	}
	return out, nil
}
