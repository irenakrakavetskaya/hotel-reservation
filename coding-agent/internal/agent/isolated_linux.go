//go:build linux

package agent

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/workspace"
	copilot "github.com/microsoft/copilot-sdk/go/v2"
	"golang.org/x/sys/unix"
)

var imageID = regexp.MustCompile(`^sha256:[0-9a-f]{64}$`)
var phpunitFailureName = regexp.MustCompile(`^[0-9]+\) [A-Za-z0-9_\\:() /#-]+$`)
var phpunitSummary = regexp.MustCompile(`^Tests: [0-9]+, Assertions: [0-9]+(?:, [A-Za-z]+: [0-9]+)*\.$`)
var phpunitOK = regexp.MustCompile(`^OK \([0-9]+ tests?, [0-9]+ assertions?\)$`)

type dockerResource struct{ kind, name string }

type isolatedDocker struct {
	dir       string
	token     string
	resources []dockerResource
}

type isolatedOutput struct {
	head      bytes.Buffer
	tail      []byte
	truncated bool
}

func (b *isolatedOutput) Write(p []byte) (int, error) {
	n := len(p)
	remaining := workspace.MaxOutput/2 - b.head.Len()
	if remaining > len(p) {
		remaining = len(p)
	}
	if remaining > 0 {
		_, _ = b.head.Write(p[:remaining])
		p = p[remaining:]
	}
	if len(p) > 0 {
		b.tail = append(b.tail, p...)
		if len(b.tail) > workspace.MaxOutput/2 {
			b.truncated = true
			b.tail = append([]byte(nil), b.tail[len(b.tail)-workspace.MaxOutput/2:]...)
		}
	}
	return n, nil
}

func (b *isolatedOutput) bytes() []byte {
	data := append([]byte(nil), b.head.Bytes()...)
	if b.truncated {
		data = append(data, []byte("\n[output truncated]\n")...)
	}
	return append(data, b.tail...)
}

func newIsolatedDocker(dir string) (*isolatedDocker, error) {
	var random [16]byte
	if _, err := rand.Read(random[:]); err != nil {
		return nil, err
	}
	config := filepath.Join(dir, "docker-config")
	if err := os.Mkdir(config, 0700); err != nil {
		return nil, err
	}
	return &isolatedDocker{dir: dir, token: hex.EncodeToString(random[:])}, nil
}

func (d *isolatedDocker) command(ctx context.Context, args ...string) (string, error) {
	cmd := exec.CommandContext(ctx, "docker", args...)
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "HOME=/nonexistent",
		"DOCKER_CONFIG=" + filepath.Join(d.dir, "docker-config"), "DOCKER_HOST=unix:///var/run/docker.sock"}
	var output isolatedOutput
	cmd.Stdout, cmd.Stderr = &output, &output
	err := cmd.Run()
	raw := output.bytes()
	if output.truncated || !workspace.SafeText(raw) {
		lines := []string{"[output omitted: too large or potentially sensitive]"}
		for _, line := range strings.Split(string(raw), "\n") {
			line = strings.TrimSpace(line)
			if phpunitFailureName.MatchString(line) || phpunitSummary.MatchString(line) || phpunitOK.MatchString(line) {
				lines = append(lines, line)
			}
		}
		return strings.Join(lines, "\n"), err
	}
	return strings.TrimSpace(string(raw)), err
}

func (d *isolatedDocker) image(ctx context.Context, name string) (string, error) {
	out, err := d.command(ctx, "image", "inspect", "--format", "{{.Id}}", name)
	if err != nil || !imageID.MatchString(out) {
		if ctx.Err() != nil {
			return "", ctx.Err()
		}
		return "", fmt.Errorf("required local image %s unavailable; no image will be pulled", name)
	}
	return out, nil
}

func (d *isolatedDocker) create(ctx context.Context, suffix, image string, options, args []string) (string, error) {
	name := "hotel-agent-" + d.token + "-" + suffix
	d.resources = append(d.resources, dockerResource{"container", name})
	cmd := []string{"create", "--pull=never", "--name", name, "--label", "io.hotel.agent.run=" + d.token}
	cmd = append(cmd, options...)
	cmd = append(cmd, image)
	cmd = append(cmd, args...)
	out, err := d.command(ctx, cmd...)
	if err != nil {
		return "", fmt.Errorf("create isolated %s: %v: %s", suffix, err, out)
	}
	return name, nil
}

func (d *isolatedDocker) network(ctx context.Context) (string, error) {
	name := "hotel-agent-" + d.token + "-network"
	d.resources = append(d.resources, dockerResource{"network", name})
	out, err := d.command(ctx, "network", "create", "--driver", "bridge", "--internal", "--label", "io.hotel.agent.run="+d.token, name)
	if err != nil {
		return "", fmt.Errorf("create isolated network: %v: %s", err, out)
	}
	out, err = d.command(ctx, "network", "inspect", "--format", "{{.Internal}}", name)
	if err != nil || out != "true" {
		return "", errors.New("cannot verify the network is internal")
	}
	return name, nil
}

func (d *isolatedDocker) verifyService(ctx context.Context, name, network, dataDir string) error {
	out, err := d.command(ctx, "container", "inspect", "--format", "{{json .HostConfig}}", name)
	if err != nil {
		return errors.New("cannot inspect isolated service")
	}
	var config struct {
		NetworkMode     string            `json:"NetworkMode"`
		Tmpfs           map[string]string `json:"Tmpfs"`
		Privileged      bool              `json:"Privileged"`
		PublishAllPorts bool              `json:"PublishAllPorts"`
		PortBindings    map[string]any    `json:"PortBindings"`
	}
	if err := json.Unmarshal([]byte(out), &config); err != nil {
		return errors.New("cannot parse isolated service configuration")
	}
	_, tmpfs := config.Tmpfs[dataDir]
	if config.NetworkMode != network || !tmpfs || config.Privileged || config.PublishAllPorts || len(config.PortBindings) != 0 {
		return errors.New("isolated service configuration is unsafe")
	}
	out, err = d.command(ctx, "container", "inspect", "--format", "{{json .Mounts}}", name)
	if err != nil {
		return errors.New("cannot inspect isolated service mounts")
	}
	var mounts []struct {
		Destination string `json:"Destination"`
	}
	if err := json.Unmarshal([]byte(out), &mounts); err != nil {
		return errors.New("cannot parse isolated service mounts")
	}
	for _, mount := range mounts {
		if mount.Destination == dataDir {
			return errors.New("isolated service data directory is not exclusively temporary")
		}
	}
	return nil
}

func (d *isolatedDocker) cleanup() error {
	ctx, cancel := context.WithTimeout(context.Background(), 90*time.Second)
	defer cancel()
	var problems []string
	for i := len(d.resources) - 1; i >= 0; i-- {
		r := d.resources[i]
		format := `{{index .Config.Labels "io.hotel.agent.run"}}`
		if r.kind == "network" {
			format = `{{index .Labels "io.hotel.agent.run"}}`
		}
		label, err := d.command(ctx, r.kind, "inspect", "--format", format, r.name)
		if err != nil {
			if strings.Contains(label, "No such") {
				continue
			}
			problems = append(problems, "cannot verify "+r.name)
			continue
		}
		if label != d.token {
			problems = append(problems, "refusing to remove unowned "+r.name)
			continue
		}
		args := []string{r.kind, "rm"}
		if r.kind == "container" {
			args = append(args, "--force", "--volumes")
		}
		args = append(args, r.name)
		if _, err := d.command(ctx, args...); err != nil {
			problems = append(problems, "cannot remove "+r.name)
		}
	}
	if len(problems) != 0 {
		return errors.New(strings.Join(problems, "; "))
	}
	return nil
}

func (d *isolatedDocker) run(ctx context.Context, suffix, image, network, workdir, envFile, entrypoint string, args ...string) (string, error) {
	options := []string{"--network", network, "--user", fmt.Sprintf("%d:%d", os.Getuid(), os.Getgid()),
		"--cap-drop=ALL", "--security-opt=no-new-privileges", "--pids-limit=256", "--read-only",
		"--tmpfs", "/tmp:rw,nosuid,nodev,size=256m", "--workdir", workdir,
		"--mount", "type=bind,src=" + filepath.Join(d.dir, "project") + ",dst=/work",
		"--env-file", envFile, "--env", "APP_DB_USER", "--env", "APP_DB_PASSWORD", "--env", "APP_DB_NAME",
		"--entrypoint", entrypoint}
	name, err := d.create(ctx, suffix, image, options, args)
	if err != nil {
		return "", err
	}
	out, err := d.command(ctx, "start", "--attach", name)
	if err != nil {
		return out, fmt.Errorf("%s failed: %w", suffix, err)
	}
	return out, nil
}

func makeEnvironment(dir, password string) (string, error) {
	p := filepath.Join(dir, "environment")
	values := []string{
		"APP_ENV=test", "APP_DEBUG=1", "APP_SECRET=isolated-test-only",
		"HOME=/tmp", "CI=1", "DEFAULT_URI=http://localhost",
		"DATABASE_URL=postgresql://hotel:" + password + "@agent-db:5432/hotel_reservations_test?serverVersion=18&charset=utf8",
		"REDIS_URL=redis://agent-redis:6379", "TEST_REDIS_URL=redis://agent-redis:6379",
		"APP_CACHE_DSN=redis://agent-redis:6379", "JWT_PASSPHRASE=",
		"MESSENGER_TRANSPORT_DSN=in-memory://", "MESSENGER_REPORT_TRANSPORT_DSN=in-memory://",
		"CENTRIFUGO_URL=http://127.0.0.1:8000", "CENTRIFUGO_API_KEY=isolated-test-only",
		"CENTRIFUGO_TOKEN_SECRET=isolated-test-only-not-a-real-secret-0000",
	}
	if err := os.WriteFile(p, []byte(strings.Join(values, "\n")+"\n"), 0600); err != nil {
		return "", err
	}
	return p, nil
}

func prepareScratch(ctx context.Context, w *workspace.Workspace, dir string, frontend bool) error {
	project := filepath.Join(dir, "project")
	if err := os.Mkdir(project, 0700); err != nil {
		return err
	}
	if err := w.Snapshot(ctx, project, frontend); err != nil {
		return err
	}
	backend := filepath.Join(project, "backend")
	if err := os.WriteFile(filepath.Join(backend, ".env"), []byte("APP_ENV=test\n"), 0600); err != nil {
		return err
	}
	for _, name := range []string{"var/cache", "var/log", "config/jwt"} {
		if err := os.MkdirAll(filepath.Join(backend, name), 0700); err != nil {
			return err
		}
	}
	return nil
}

func createJWTKeys(dir string) error {
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		return err
	}
	private, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		return err
	}
	public, err := x509.MarshalPKIXPublicKey(&key.PublicKey)
	if err != nil {
		return err
	}
	base := filepath.Join(dir, "project", "backend", "config", "jwt")
	if err := os.WriteFile(filepath.Join(base, "private.pem"), pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: private}), 0600); err != nil {
		return err
	}
	return os.WriteFile(filepath.Join(base, "public.pem"), pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: public}), 0600)
}

func randomPassword() (string, error) {
	var b [24]byte
	if _, err := rand.Read(b[:]); err != nil {
		return "", err
	}
	return hex.EncodeToString(b[:]), nil
}

func (d *isolatedDocker) wait(ctx context.Context, name string, args ...string) error {
	for i := 0; i < 60; i++ {
		if _, err := d.command(ctx, append([]string{"exec", name}, args...)...); err == nil {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(time.Second):
		}
	}
	return fmt.Errorf("%s did not become ready", name)
}

func resultOutput(out string) string {
	if out == "" {
		return "(no output)"
	}
	return out
}

func invocationContext(inv copilot.ToolInvocation) context.Context {
	if inv.TraceContext == nil {
		return context.Background()
	}
	return inv.TraceContext
}

func scratch(fn func(string, *isolatedDocker) error) (result error) {
	dir, err := os.MkdirTemp("", "hotel-agent-scratch-")
	if err != nil {
		return err
	}
	defer func() {
		if err := os.RemoveAll(dir); err != nil {
			result = errors.Join(result, fmt.Errorf("remove private scratch directory: %w", err))
		}
	}()
	d, err := newIsolatedDocker(dir)
	if err != nil {
		return err
	}
	defer func() {
		if err := d.cleanup(); err != nil {
			result = errors.Join(result, fmt.Errorf("isolated resource cleanup: %w", err))
		}
	}()
	return fn(dir, d)
}

func (h *Host) backendTests(inv copilot.ToolInvocation) (any, error) {
	ctx := invocationContext(inv)
	if !h.Console.approve(ctx, "Create a private scratch copy and disposable PostgreSQL and Redis containers on an internal Docker network? Local images only; project tests can execute code.") {
		return nil, errors.New("user rejected isolated test setup")
	}
	if !h.Console.approve(ctx, "Run migrations only against the newly created disposable test database?") {
		return nil, errors.New("user rejected isolated migrations")
	}
	if !h.Console.approve(ctx, "Run backend tests against the disposable services and generated test keys?") {
		return nil, errors.New("user rejected backend tests")
	}
	ctx, cancel := context.WithTimeout(ctx, 15*time.Minute)
	defer cancel()
	var testOutput string
	err := scratch(func(dir string, d *isolatedDocker) error {
		backend, err := d.image(ctx, "docker_backend")
		if err != nil {
			return err
		}
		postgres, err := d.image(ctx, "postgres:18-alpine")
		if err != nil {
			return err
		}
		redis, err := d.image(ctx, "redis:7-alpine")
		if err != nil {
			return err
		}
		if err := prepareScratch(ctx, h.Workspace, dir, false); err != nil {
			return err
		}
		if err := createJWTKeys(dir); err != nil {
			return err
		}
		password, err := randomPassword()
		if err != nil {
			return err
		}
		env, err := makeEnvironment(dir, password)
		if err != nil {
			return err
		}
		dbEnv := filepath.Join(dir, "postgres-environment")
		if err := os.WriteFile(dbEnv, []byte("POSTGRES_USER=hotel\nPOSTGRES_PASSWORD="+password+"\nPOSTGRES_DB=hotel_reservations_test\n"), 0600); err != nil {
			return err
		}
		network, err := d.network(ctx)
		if err != nil {
			return err
		}
		db, err := d.create(ctx, "postgres", postgres, []string{"--network", network, "--network-alias", "agent-db",
			"--tmpfs", "/var/lib/postgresql:rw,size=1g", "--env-file", dbEnv}, nil)
		if err != nil {
			return err
		}
		cache, err := d.create(ctx, "redis", redis, []string{"--network", network, "--network-alias", "agent-redis",
			"--tmpfs", "/data:rw,size=128m", "--entrypoint", "redis-server"}, []string{"--save", "", "--appendonly", "no"})
		if err != nil {
			return err
		}
		if err := d.verifyService(ctx, db, network, "/var/lib/postgresql"); err != nil {
			return err
		}
		if err := d.verifyService(ctx, cache, network, "/data"); err != nil {
			return err
		}
		for _, name := range []string{db, cache} {
			if out, err := d.command(ctx, "start", name); err != nil {
				return fmt.Errorf("start isolated service: %v: %s", err, out)
			}
		}
		if err := d.wait(ctx, db, "pg_isready", "-U", "hotel", "-d", "hotel_reservations_test"); err != nil {
			return err
		}
		if err := d.wait(ctx, cache, "redis-cli", "ping"); err != nil {
			return err
		}
		if out, err := d.run(ctx, "php-version", backend, "none", "/work/backend", env, "php", "-r", "exit(PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 90000 ? 0 : 1);"); err != nil {
			return fmt.Errorf("backend image needs PHP 8.5 or later below 9: %w: %s", err, out)
		}
		if out, err := d.run(ctx, "migrate", backend, network, "/work/backend", env, "php", "bin/console", "doctrine:migrations:migrate", "--no-interaction"); err != nil {
			return fmt.Errorf("isolated migration failed: %w: %s", err, out)
		}
		testOutput, err = d.run(ctx, "tests", backend, network, "/work/backend", env, "php", "vendor/bin/phpunit", "--colors=never")
		if err != nil {
			return fmt.Errorf("backend tests failed: %w: %s", err, resultOutput(testOutput))
		}
		return nil
	})
	if err != nil {
		h.Checks = append(h.Checks, "backend-tests: failed")
		return nil, err
	}
	h.Checks = append(h.Checks, "backend-tests: passed")
	return "Isolated backend tests passed. Output:\n" + resultOutput(testOutput), nil
}

func generatedFile(dir, name string) ([]byte, error) {
	root, err := os.Open(filepath.Join(dir, "project"))
	if err != nil {
		return nil, err
	}
	defer root.Close()
	fd, err := unix.Openat2(int(root.Fd()), name, &unix.OpenHow{
		Flags:   unix.O_RDONLY | unix.O_CLOEXEC | unix.O_NONBLOCK,
		Resolve: unix.RESOLVE_BENEATH | unix.RESOLVE_NO_SYMLINKS | unix.RESOLVE_NO_MAGICLINKS | unix.RESOLVE_NO_XDEV,
	})
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), name)
	defer f.Close()
	info, err := f.Stat()
	var st unix.Stat_t
	if err != nil || !info.Mode().IsRegular() || unix.Fstat(fd, &st) != nil || st.Nlink != 1 {
		return nil, errors.New("generated output is not a single-link regular file")
	}
	data, err := io.ReadAll(io.LimitReader(f, workspace.MaxFile+1))
	if err != nil || len(data) > workspace.MaxFile || !workspace.SafeText(data) {
		return nil, errors.New("generated output is unreadable, oversized, binary, or potentially sensitive")
	}
	return data, nil
}

func validateGenerated(paths map[string][]byte) error {
	var schema struct {
		OpenAPI string                     `json:"openapi"`
		Paths   map[string]json.RawMessage `json:"paths"`
	}
	if err := json.Unmarshal(paths["openapi.json"], &schema); err != nil || !strings.HasPrefix(schema.OpenAPI, "3.") || len(schema.Paths) == 0 {
		return errors.New("generated OpenAPI document has an invalid shape")
	}
	types := paths["frontend/lib/openapi.d.ts"]
	if !bytes.Contains(types, []byte("export interface paths {")) || !bytes.Contains(types, []byte("export interface components {")) {
		return errors.New("generated TypeScript declarations have an invalid shape")
	}
	return nil
}

func (h *Host) generateAPI(_ emptyArg, inv copilot.ToolInvocation) (any, error) {
	h.Console.Mu.Lock()
	defer h.Console.Mu.Unlock()
	paths := []string{"openapi.json", "frontend/lib/openapi.d.ts"}
	if !h.Approved || !h.Allowed[paths[0]] || !h.Allowed[paths[1]] {
		return nil, errors.New("both generated output paths must be in the approved scope")
	}
	ctx := invocationContext(inv)
	if !h.Console.approve(ctx, "Generate OpenAPI and frontend types in a private scratch copy using local Docker images with networking disabled? Project generators execute code.") {
		return nil, errors.New("user rejected scratch generation")
	}
	ctx, cancel := context.WithTimeout(ctx, 10*time.Minute)
	defer cancel()
	outputs := make(map[string][]byte, len(paths))
	err := scratch(func(dir string, d *isolatedDocker) error {
		backend, err := d.image(ctx, "docker_backend")
		if err != nil {
			return err
		}
		node, err := d.image(ctx, "node:22-alpine")
		if err != nil {
			return err
		}
		if err := prepareScratch(ctx, h.Workspace, dir, true); err != nil {
			return err
		}
		env, err := makeEnvironment(dir, "unused")
		if err != nil {
			return err
		}
		if out, err := d.run(ctx, "openapi", backend, "none", "/work/backend", env, "/bin/sh", "bin/openapi-dump"); err != nil {
			return fmt.Errorf("OpenAPI generation failed: %w: %s", err, resultOutput(out))
		}
		if out, err := d.run(ctx, "types", node, "none", "/work/frontend", env, "npm", "run", "gen:api"); err != nil {
			return fmt.Errorf("frontend type generation failed: %w: %s", err, resultOutput(out))
		}
		for _, name := range paths {
			data, err := generatedFile(dir, name)
			if err != nil {
				return fmt.Errorf("invalid generated %s: %w", name, err)
			}
			outputs[name] = data
		}
		return validateGenerated(outputs)
	})
	if err != nil {
		return nil, err
	}
	return h.applyGenerated(paths, outputs, inv)
}

func (h *Host) applyGenerated(paths []string, outputs map[string][]byte, inv copilot.ToolInvocation) (any, error) {
	applied := 0
	for _, name := range paths {
		before, err := h.Workspace.Read(name)
		if err != nil {
			return nil, err
		}
		if bytes.Equal(before, outputs[name]) {
			continue
		}
		if _, err := h.editLocked(editArg{Path: name, Content: string(outputs[name])}, inv); err != nil {
			return nil, fmt.Errorf("generated output %s not applied; earlier approved outputs may already have been applied: %w", name, err)
		}
		applied++
	}
	if applied == 0 {
		return "Scratch generation completed; no outputs changed.", nil
	}
	return "Scratch generation completed; each changed output was separately approved and applied.", nil
}
