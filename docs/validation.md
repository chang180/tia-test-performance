# Initial validation

Environment: macOS ARM64, PHP 8.4, PCOV 1.0.12, Pest 5.3.7, Node 26, Vite+ 1.9.0/core 8.4.0, Vue 3.5.47, TypeScript 6.0.3.

| Check | Result |
| --- | --- |
| PHP unit suite | 57 passed, 139 assertions |
| Vue/Vite resolver fixtures | 11 passed |
| Pint | Pass |
| Package full regression | 57 passed, 3.80 s wall time |
| Initial PCOV baseline | 57 passed, 3.93 s wall time |
| Warm baseline | 57 replayed, 0.49 s wall time |
| Independent Composer consumer installation | Passed |
| Consumer full suite and first baseline | 2 passed each |
| Consumer warm run | 2 replayed |
| Consumer change to one application class | 1 affected, 1 replayed |

The consumer test used a temporary unrelated PHP repository with two separate application classes and two Pest tests, installed the package via Composer path repository (mirrored, not symlinked), called PestIntegration::configure, and invoked the actual Composer binary proxy. The fixture was cleaned afterward.

These are local observations, not a universal performance guarantee. The standalone extraction has not been tested on Windows/Linux or against every Laravel/Vite configuration. Keep a full regression gate and verify your own project.
