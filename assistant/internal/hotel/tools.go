package hotel

import (
	"fmt"
	"net/url"

	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

type searchParams struct {
	City string `json:"city,omitempty" jsonschema:"City name, optional"`
}

type roomTypesParams struct {
	HotelID int `json:"hotelId" jsonschema:"Hotel ID"`
}

type availabilityParams struct {
	HotelID    int    `json:"hotelId" jsonschema:"Hotel ID"`
	RoomTypeID int    `json:"roomTypeId" jsonschema:"Room type ID"`
	StartDate  string `json:"startDate" jsonschema:"Check-in date, YYYY-MM-DD"`
	EndDate    string `json:"endDate" jsonschema:"Check-out date, YYYY-MM-DD"`
	Guests     int    `json:"guests" jsonschema:"Number of guests, 1 to 20"`
}

// Tools returns the read-only tools the model may call.
func Tools(api *Client) []copilot.Tool {
	tools := []copilot.Tool{
		copilot.DefineTool("search_hotels", "List hotels, optionally in one city.",
			func(p searchParams, inv copilot.ToolInvocation) (any, error) {
				path := "/v1/hotels"
				if p.City != "" {
					path += "?" + url.Values{"city": {p.City}}.Encode()
				}
				var hotels []hotel
				if err := api.get(inv.TraceContext, path, &hotels); err != nil {
					return nil, err
				}
				return hotels[:min(len(hotels), 10)], nil
			}),
		copilot.DefineTool("list_room_types", "List the room types of one hotel.",
			func(p roomTypesParams, inv copilot.ToolInvocation) (any, error) {
				var types []roomType
				err := api.get(inv.TraceContext, fmt.Sprintf("/v1/hotels/%d/room-types", p.HotelID), &types)
				return types, err
			}),
		copilot.DefineTool("check_availability", "Availability and total price of one room type.",
			func(p availabilityParams, inv copilot.ToolInvocation) (any, error) {
				return api.check(inv.TraceContext, p)
			}),
	}
	for i := range tools {
		tools[i].SkipPermission = true // read-only
	}
	return tools
}
