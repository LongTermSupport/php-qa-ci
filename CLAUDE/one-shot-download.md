# phpqaciRepo.oneShotDownload

No class builds its own HTTP stream context. A single request fails its caller on one timeout or
5xx, which has failed a required check.

## Correct construction

Take the download as a `Closure` and give it `RetryingFetch`:

```php
$fetch = RetryingFetch::overHttp(self::TIMEOUT_SECONDS)->__invoke(...);
```
