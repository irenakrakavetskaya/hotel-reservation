# Hotel AI Assistant

The optional hotel assistant helps signed-in customers explore hotels, room
types, availability, and prices. It uses the GitHub Copilot SDK through a
separate Go service.

The assistant is **read-only**: it cannot create, view, pay for, or cancel
reservations. Its answers may be inaccurate or outdated. Check availability
and the final price on the room page before booking.

This feature is disabled by default and has not been validated with every
Copilot account or model. The assistant image is not currently published or
deployed by the release workflow.

## Prerequisites

- The local application can run with Docker Compose; see
  [Local Development](development.md).
- A GitHub account and token supported by the
  [Copilot SDK authentication requirements](https://docs.github.com/en/copilot/how-tos/copilot-sdk/auth/authenticate).
  For a fine-grained personal access token, follow GitHub's current
  instructions for the **Copilot Requests** account permission and verify
  that the account has Copilot access.
- A model ID available to that account. The Compose default is
  `claude-haiku-5.5`, but its availability has not been verified for your
  account. Select a supported ID from the SDK's `ListModels` results if the
  default is unavailable.
- Internet access from the assistant container to GitHub Copilot.

Requests can consume Copilot usage or credits belonging to the configured
account. Check current [model pricing](https://docs.github.com/en/copilot/reference/copilot-billing/models-and-pricing)
and account limits before using the feature. Per-user application rate
limits are not a spending cap. Before serving a public site, review GitHub's
current terms, billing, and
[server-to-server authentication guidance](https://docs.github.com/en/copilot/how-tos/copilot-sdk/auth/server-to-server-tokens);
the current service configuration uses one token for its requests.

## Configure the local stack

1. If needed, create a fine-grained token in
   [GitHub personal access token settings](https://github.com/settings/personal-access-tokens/new).
   Treat it as a password. Do not paste it into chat, commit it, or put it in
   browser-accessible configuration.
2. Generate a separate random internal secret on your own machine:

   ```bash
   openssl rand -hex 32
   ```

   Copy the output privately. This is an application secret you generate,
   not a token issued by GitHub.
3. Edit `docker/.env`, creating it if needed. **Preserve any existing
   settings** in that file. Add or update these entries, replacing the
   placeholders with your own values:

   ```dotenv
   ASSISTANT_ENABLED=1
   COPILOT_GITHUB_TOKEN=<your-copilot-token>
   ASSISTANT_INTERNAL_SECRET=<your-generated-secret>
   # Optional: override the Compose default with an available model ID.
   ASSISTANT_MODEL=<available-model-id>
   ```

   Omit the `ASSISTANT_MODEL` line to use the Compose default. Remove
   placeholder angle brackets when providing values. Keep `docker/.env`
   uncommitted and readable only by the appropriate local user; do not share
   its contents or include them in logs.

For Docker Compose, do not put the Copilot token in `backend/.env`. Compose
passes `COPILOT_GITHUB_TOKEN` only to the Go service, and passes the same
`ASSISTANT_INTERNAL_SECRET` to both Symfony and the Go service. The frontend
receives only the enable flag. `ASSISTANT_SERVICE_URL` defaults to the
internal Compose address `http://assistant:3001`; ordinarily it does not
need to be set.

## Start and use the assistant

From the repository root, explicitly select the environment file and enable
the assistant profile:

```bash
docker compose --env-file docker/.env -f docker/docker-compose.yml \
  --profile assistant up -d --build
```

Compose starts the normal application services and the optional assistant.
The normal one-shot migration service also runs; see
[Local Development](development.md) for initialization and JWT keys. No
assistant port is published to the host.

1. Open [http://localhost:8090](http://localhost:8090), or use your configured
   local HTTP port.
2. Sign in with an application account. Select **Assistant** in the navigation
   or visit `/assistant`.
3. Ask a question with a city, check-in and checkout dates, and guest count.
   For example: “Find a room for two in Paris from 2027-03-12 to
   2027-03-15.” Replace those example dates with a future stay.
4. Follow a returned hotel room link to check current availability and price.
   If you want to book, use the normal booking flow on that page.

The assistant may ask for missing details. Stay dates are check-in inclusive
and checkout exclusive. Its availability tool accepts stays starting today or
later in UTC, lasting 1–30 nights, and 1–20 guests. Hotel city filtering uses
the existing API's exact, case-sensitive match. The hotel search tool returns
at most 10 results.

## Conversations, limits, and privacy

- Each message is limited to 1,000 characters. Sending is disabled while a
  reply is pending.
- Symfony limits each signed-in user to 10 requests per minute and 100 per
  day. Exceeding a limit returns HTTP `429`; wait before trying again.
- Symfony stores up to five question-and-answer exchanges per user and
  conversation in its application cache for 30 minutes after the last
  successful exchange. Reloading or leaving the page creates a new chat
  session; earlier cached exchanges may remain until their TTL expires.
- Messages and relevant tool results are sent to GitHub Copilot and its model
  provider. Do not enter personal, payment, or other sensitive information.
  Provider processing and retention are governed by current provider terms.
- The browser uses the same-origin customer proxy; the application JWT remains
  in an HttpOnly cookie. The Copilot token stays in the Go service and is not
  sent to the browser or Symfony.

## Troubleshooting

| Symptom | What to check |
|---|---|
| Assistant link missing or `/assistant` returns 404 | Sign in, ensure `ASSISTANT_ENABLED=1` is in the selected Compose environment file, and recreate the frontend. The flag is read by the server, not browser JavaScript. |
| Sign-in prompt or HTTP 401 | Sign in again; Symfony requires an authenticated user. |
| Usage limit or HTTP 429 | Wait and retry after the applicable limit window. |
| Assistant unavailable or HTTP 503 | Check that the assistant profile is running, both services received the same nonempty internal secret, the token is valid and permitted for Copilot, the configured model is available, and the container can reach GitHub. |
| No useful hotel results | Confirm the city spelling and case, dates, and guest count; check the normal hotel pages for available data. |

Inspect service status and, if necessary, logs locally:

```bash
docker compose --env-file docker/.env -f docker/docker-compose.yml \
  --profile assistant ps
docker compose --env-file docker/.env -f docker/docker-compose.yml \
  --profile assistant logs --tail=100 assistant
```

Logs can contain sensitive information. Review and redact them before
sharing; do not publish tokens, internal secrets, messages, or personal data.

## Disable or rotate credentials

To disable the UI, set `ASSISTANT_ENABLED=0` in `docker/.env` and recreate
the frontend. Stop the optional assistant service as well:

```bash
docker compose --env-file docker/.env -f docker/docker-compose.yml \
  --profile assistant stop assistant
docker compose --env-file docker/.env -f docker/docker-compose.yml \
  up -d --force-recreate frontend
```

The protected Symfony endpoint still exists but returns `503` while the Go
service is unavailable. To rotate the internal secret, update its single
Compose environment value and recreate both backend and assistant so they
receive the same new value. To rotate the Copilot token, update the value and
recreate the assistant container. Revoke old tokens through GitHub when
appropriate. Never put secrets in command arguments or build arguments.

## Developer checks

From the repository root, with the Go version declared by `assistant/go.mod`:

```bash
(cd assistant/cmd/assistant && go tool bundler)
(cd assistant && go test ./... && go vet ./... && go build ./...)
```

The bundler downloads the SDK-matched runtime; run it again after changing the
SDK version or target platform. Automated tests use stubs and do not require a
live model request. A manual chat sends data to Copilot and may consume usage.
See [API](api.md) for the `POST /v1/assistant` contract and
[Operations](operations.md) for operational guidance.
