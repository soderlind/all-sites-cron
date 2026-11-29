# Redis Queue - Quick Start Guide

## What is it?

When you use deferred mode (`?defer=1`), the plugin can queue jobs to Redis instead of processing them immediately. This makes it more reliable and scalable.

## Do I need Redis?

**No!** Redis is completely optional. The plugin will:
- ✅ Use Redis only when you opt in
- ✅ Fall back to the FastCGI method if Redis is not available
- ✅ Work exactly as before if you don't have Redis

## How do I enable it?

Set up a worker that calls `/process-queue` (see [REDIS-QUEUE.md](REDIS-QUEUE.md#worker-setup)), then opt in:

```php
add_filter( 'all_sites_cron_use_redis_queue', '__return_true' );
```

Without a worker, queued jobs never run — that's why it's opt-in.

## Quick Test

### 1. Check if you have Redis:
```bash
php -m | grep redis
redis-cli ping
```

### 2. Queue a job:
```bash
curl "https://example.com/wp-json/all-sites-cron/v1/run?defer=1"
```

If the queue is enabled and Redis is available, you'll see:
```json
{
  "success": true,
  "status": "queued",
  "message": "Cron job queued to Redis for background processing",
  "mode": "redis"
}
```

### 3. Set up a worker (cron job):
```bash
# Add to crontab (runs every minute)
* * * * * curl -X POST -s https://example.com/wp-json/all-sites-cron/v1/process-queue
```

That's it!

## When should I use Redis?

Use Redis if you have:
- ✅ Large networks (500+ sites)
- ✅ High-frequency scheduling
- ✅ Need for job persistence
- ✅ Multiple web servers

Otherwise, the FastCGI method works great!

## Configuration (Optional)

If Redis is not on localhost:

```php
// wp-config.php
add_filter( 'all_sites_cron_redis_host', fn() => 'redis.example.com' );
add_filter( 'all_sites_cron_redis_port', fn() => 6379 );
```

To disable it again, remove the filter (or return `false`).

## More Information

See [REDIS-QUEUE.md](REDIS-QUEUE.md) for complete documentation.
