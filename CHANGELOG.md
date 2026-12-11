# Changelog

## 0.1.0 (2026-12-11)


### Features

* **bootstrap:** boot the spool's drain without recording ([#2](https://github.com/nlemoine/wp-observability/issues/2)) ([0c076dc](https://github.com/nlemoine/wp-observability/commit/0c076dc34a2ef8fa27ae888f77d9859410b4ea12))
* initial release ([0b5da1a](https://github.com/nlemoine/wp-observability/commit/0b5da1ad58abe12d85cca8afa308724cc48cb12e))
* **metrics:** name the request on the query and cache counters ([05b5141](https://github.com/nlemoine/wp-observability/commit/05b5141f0b52bb8cf9a70c23e10f271cf5f8324c))
* **resource:** write host.name on the resource by default ([fafc2e2](https://github.com/nlemoine/wp-observability/commit/fafc2e2cb5b633a8aa23da82f5e31c2639cf0fdd))
* **spans:** time the refused queries and plugin loads on the root ([42bfef5](https://github.com/nlemoine/wp-observability/commit/42bfef519158944d912ca20a88e8d13afdf5b97e))


### Bug Fixes

* **spans:** stop the sum of refused time at the largest integer ([29b659e](https://github.com/nlemoine/wp-observability/commit/29b659ed92ff06313f1dbfd5ce361f3a4b94ef69))


### Performance Improvements

* **rescue:** catch failures in run() without building a closure ([9472f1d](https://github.com/nlemoine/wp-observability/commit/9472f1d72123d69720d404ffbfc7d00969a1d1c6))


### Miscellaneous Chores

* **rector:** drop the deprecated instanceOf and earlyReturn sets ([9d4d1b9](https://github.com/nlemoine/wp-observability/commit/9d4d1b926b7790f6042c9e3e783f99943ca8c6c5))
