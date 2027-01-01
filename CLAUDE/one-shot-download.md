# phpqaciRepo.oneShotDownload

A download goes through `RetryingFetch`. A single request fails its caller on one timeout or 5xx,
which has failed a required check. The rule reports `stream_context_create`, and
`file_get_contents` of a URL written out in the code.

`LinksChecker` is outside the rule: it reads only a link's status, and a request that goes
unanswered is a warning there, not a failure.

## Correct construction

Take the download as a `Closure` and give it `RetryingFetch`:

```php
$fetch = RetryingFetch::overHttp(self::TIMEOUT_SECONDS)->__invoke(...);
```
