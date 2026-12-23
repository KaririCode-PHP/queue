# ADR-021 — queue:work for kariricode/console and a Recipe for kcli add

**Status:** Accepted (6.1.0)
**Date:** 2026-12-18

## Context

`QueueWorker` runs the jobs of a queue, but an application had to write
the process that runs it, stops it and reports. A KaririCode application
built by `kcli new` has a console and a container, and `kcli add` applies
the recipe a package declares. The driver that crosses processes is
`RedisDriver`; `MemoryDriver` keeps jobs in the process that dispatched
them.

## Decision

- `QueueWorkCommand`, `queue:work`, runs the worker of the application's
  queue until SIGINT or SIGTERM (with ext-pcntl), or until `--max-jobs`,
  and prints how many jobs it processed and how many failed.
- `QueueServiceProvider` takes an optional closure for the driver, bound
  as `QueueDriver` and resolved once, and binds the command when
  kariricode/console is installed. The console stays in `require-dev` and
  `suggest`.
- `extra.kariricode.recipe` writes `config/packages/queue.php`: the queue
  `QUEUE_NAME` on `RedisDriver` at `REDIS_HOST` and `REDIS_PORT`, connected
  on first use, and the command; the three variables go to `.env.example`.

## Consequences

- `kcli add queue` and `php bin/console queue:work` give the application a
  worker with no process of its own to write.
- The recipe needs ext-redis and a Redis server when the queue is first
  used; an application without them keeps `MemoryDriver` by removing the
  closure.
- The handlers of the jobs stay the application's: it registers them on
  `JobQueue` in a provider of its own.

## Amendment — 2026-12-22

The recipe refuses a `REDIS_PORT` that is not a port when the application
boots (`InvalidConfigurationException::notAPort()`, QU_4001). It cast the value,
so `many` became the port 0 and `6379abc` the port 6379, and the first job
failed with a connection error that named neither.

The recipe gives the host and the port to the constructor of `Redis`, which
connects on the first command (phpredis 6). It connected when the driver was
resolved, and registering a handler on `JobQueue` resolves it: an application
that did so in `boot()`, as the recipe says, opened a connection on every HTTP
request and did not start without the server.

The recipe signs each job with `QUEUE_KEY`. It used the default serializer, which
unserializes any class it reads (ADR-010): who could write to that Redis could
build objects of any class of the application. The key is read when the driver
is, so `container:compile` and an HTTP request that dispatches nothing need
none, and there is no default to forget.

An application that has `config/packages/queue.php` keeps its file: `kcli add`
does not write over it.

## Alternatives Considered

- **A database driver as the default.** The package has none; a recipe
  can only use the drivers that exist.
- **kariricode/console in `require`.** The runtime keeps to the event-loop,
  promise and PSR-14 integrations being optional (ADR-003).

## References

- Workers and Service provider, README; ADR-003, ADR-005.
- kcli add and recipes: kariricode/cli ADR-017.
