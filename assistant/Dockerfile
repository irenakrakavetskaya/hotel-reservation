FROM golang:1.27.4-bookworm AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
# Downloads the Copilot runtime so go build can embed it.
RUN cd cmd/assistant && go tool bundler && CGO_ENABLED=0 go build -trimpath -o /assistant .

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates \
  && rm -rf /var/lib/apt/lists/* && useradd --create-home app
COPY --from=build /assistant /usr/local/bin/assistant
USER app
CMD ["assistant"]
