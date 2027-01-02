# Changelog

## [1.0.0-beta.41](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.40...v1.0.0-beta.41) (2027-01-01)


### Bug Fixes

* **archive:** adopt updater-support beta.24 custody ([#396](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/396)) ([174cb6c](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/174cb6cb5b90477389c0a6cfc72577de82cc0989))

## [1.0.0-beta.40](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.39...v1.0.0-beta.40) (2026-12-28)


### Bug Fixes

* **security:** harden DNS ranges and redirect/WP_Error tests ([#382](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/382)) ([0eb0526](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0eb05261777dd5efeec67101ab7c101fac9b42d7))
* **transport:** allow public HTTPS redirects by default ([#377](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/377)) ([a6e05e8](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/a6e05e8667062186868af61688aaf508bbc3e3b1))

## [1.0.0-beta.39](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.38...v1.0.0-beta.39) (2026-12-28)


### Features

* **faults:** add blocked_by_site and credential_missing ([#374](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/374)) ([fda1439](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/fda1439faa67b42ce0bf60259fdd9db242e922cf))

## [1.0.0-beta.38](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.37...v1.0.0-beta.38) (2026-12-27)


### Bug Fixes

* **support:** sync updater-support beta.23 ([#372](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/372)) ([df83555](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/df83555f48024850a7cc2be5794be0dddbd06b33))

## [1.0.0-beta.37](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.36...v1.0.0-beta.37) (2026-12-27)


### Bug Fixes

* **discovery:** report no_newer_candidate when up to date ([#368](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/368)) ([5d3d889](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/5d3d889227c52cdff7e4db6a5f1e67b05ef239c3))

## [1.0.0-beta.36](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.35...v1.0.0-beta.36) (2026-12-26)


### Features

* add native WP chrome, refined API defaults, and hygiene ([#328](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/328)) ([6957dd8](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6957dd806f4453c377cbff9985d1f6a6e54f5d77))


### Bug Fixes

* **archive:** reject multi-plugin ZIPs and align requirements ([#353](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/353)) ([d57ed29](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/d57ed299cdde6d7c8120ec68472dc2d407a13a33))
* **bootstrap:** report broker_origin_invalid, simplify runtime ([#347](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/347)) ([cb774ff](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/cb774ff76c9291f0e275cf2bba67af231cf571bf))
* **download:** report failed DNS lookups by name ([#323](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/323)) ([ee340ad](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ee340ad0862a78fdef8df5be73da3da1078891e9))
* harden archive, modal, lock, and pre-election bootstrap ([#334](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/334)) ([341a556](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/341a556272cb806e8787ed403fe4867220520ef8))
* **runtime:** harden candidate checks and lazy-load containment ([#348](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/348)) ([61b8fe6](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/61b8fe64e6a4bd26d7d2afbd68249ad38d2636dd))
* **runtime:** harden maintenance, DNS, and admin status checks ([#363](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/363)) ([77be42b](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/77be42b0e6164a18ec17fa47fc48f6d4438b3266))
* **runtime:** preserve ETags, verify origins, lazy-load runtime ([#343](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/343)) ([35bf7ee](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/35bf7eeed9930f9ce4849854035be1d64bba0adf))
* **security:** harden listing limits, redirects, and temp files ([#315](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/315)) ([e7a6d9e](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e7a6d9eb7c7f64e3634950fb1324dd97fae23f33))
* **support:** sync beta.22 helpers and retire FileCustody ([#354](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/354)) ([fb1c59f](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/fb1c59f635b1cb22c2c46e547ffb417b2a225e18))
* **updater:** unify shared lock/ZIP primitives and cut state ([#337](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/337)) ([581b9e0](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/581b9e00edcf2f565e21a642987eb7a47f22746b))
* **wordpress,ci:** disarm temp-backup, align lock, harden DNS ([#311](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/311)) ([54275c3](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/54275c350d7b7980ea56b69d08a8035b94ff76cb))
* **wordpress:** adopt beta.21 custody, crash, and target guards ([0df7b23](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0df7b238289d2d7a0d78bd0f6e338a455a546513)), closes [#338](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/338) [#340](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/340)
* **wordpress:** harden hooks, rollback, discovery, policy, cli ([#349](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/349)) ([5b73afe](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/5b73afe472ac7800b9d8f8922b603560cb914768))
* **wordpress:** harden theme roots, WP version read, and guards ([#355](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/355)) ([2688308](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/268830878bf2f3c26172f29274f393676da9b2d1))

## [1.0.0-beta.35](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.34...v1.0.0-beta.35) (2026-12-20)


### ⚠ BREAKING CHANGES

* **api:** unify hooks, failure codes, and observer handling ([#300](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/300))
* **api:** simplify assurance facts, always return rejections ([#299](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/299))

### Features

* **api:** simplify assurance facts, always return rejections ([#299](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/299)) ([5a251f6](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/5a251f6e201b5b1a57c4b8471d48ba745f2db666))
* **api:** unify hooks, failure codes, and observer handling ([#300](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/300)) ([f8610fa](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f8610fa39cfa26059b24fe4f29f443903cca08b8))
* **runtime:** expose failing copy slug and version ([#310](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/310)) ([6d32e55](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6d32e55a3adf4ce0cc0259a176aad4d3f182cb37))
* **runtime:** freeze protocol 15, json_manifest, and stubs ([#307](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/307)) ([00e2d4f](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/00e2d4f5ed53eb66bfcd9cbd86c9700a1b45cf5f))
* **runtime:** preserve offers, lift scan cap, add copy_to ([#296](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/296)) ([2844247](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/28442477dea37d898824e2034fbd06c62984c3e4))


### Bug Fixes

* **runtime:** defer last_check and bound Update URI length ([#292](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/292)) ([6c55e9d](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6c55e9de563d266783d03c747d891af092c3f8fb))

## [1.0.0-beta.34](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.33...v1.0.0-beta.34) (2026-12-18)


### Features

* **composer:** use rocketsarenostalgic/wp-release-updater ([#277](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/277)) ([8d78155](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/8d7815512bd1ddc34a863253c35890909a62bd00))

## [1.0.0-beta.33](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.32...v1.0.0-beta.33) (2026-12-18)


### Features

* **runtime:** support per-target closure release sources ([#269](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/269)) ([8edf955](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/8edf9556efa83d7f8808413664ad72ab2a13f691))

## [1.0.0-beta.32](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.31...v1.0.0-beta.32) (2026-12-16)


### Bug Fixes

* **broker:** isolate target faults and runtime load causes ([#265](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/265)) ([9d9941a](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/9d9941a2fbe46526f96f49a2a657862c33d1c0d9))
* **native:** surface cleanup failures and settle bulk lock ([#264](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/264)) ([8baf24a](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/8baf24a739bbbc95163c5438afb44c23d5f31d92))

## [1.0.0-beta.31](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.30...v1.0.0-beta.31) (2026-12-16)


### Features

* **native:** preserve failure causes and sync updater-support ([#261](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/261)) ([0ac6794](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0ac67946d2f3f0511d9e279fda359c51309a68b4))

## [1.0.0-beta.30](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.29...v1.0.0-beta.30) (2026-12-13)


### Features

* **observations:** emit rejection reasons on check completion ([#257](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/257)) ([21578ec](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/21578ec60f6269fb486998863623183528ea3892))

## [1.0.0-beta.29](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.28...v1.0.0-beta.29) (2026-12-12)


### Features

* **inspection:** report every independent rejection ([#254](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/254)) ([f2a11e1](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f2a11e1169a899a18b86be859d02c5c70023e655))

## [1.0.0-beta.28](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.27...v1.0.0-beta.28) (2026-12-11)


### Bug Fixes

* harden runtime selection, version sync, and error handling ([#252](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/252)) ([9122318](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/91223188c68f0483b15a232e161e687a443f62b1))

## [1.0.0-beta.27](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.26...v1.0.0-beta.27) (2026-12-08)


### Features

* **releases:** add one-shot acquire and automatic eligibility ([#243](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/243)) ([a0458c0](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/a0458c0324865c301059573b7868fb1a1d55e48a))
* **releases:** detect wrong type, repo change, mask tokens ([#248](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/248)) ([86e8f06](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/86e8f0634683a27761e4e91c1f9c4d550d273c47))

## [1.0.0-beta.26](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.25...v1.0.0-beta.26) (2026-11-28)


### Features

* **native:** add single-target check and offer update ([#239](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/239)) ([add78a2](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/add78a2a5cb182f3f6b03c83abe8a209cc075796))

## [1.0.0-beta.25](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.24...v1.0.0-beta.25) (2026-11-27)


### Features

* **native:** bind confirmed installs to inspected assets ([#236](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/236)) ([60925d5](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/60925d5b96201e9393767c4a08adaa33a6523e33))

## [1.0.0-beta.24](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.23...v1.0.0-beta.24) (2026-11-26)


### Features

* **discovery:** use metadata for routine checks ([#233](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/233)) ([f9164c3](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f9164c3280d0ddcdc7b7b2d0398c8966948d1e53))

## [1.0.0-beta.23](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.22...v1.0.0-beta.23) (2026-11-25)


### Features

* **native:** add single-target exact install and sync finalize ([#211](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/211)) ([ef3b06e](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ef3b06e245fd95e15f477e5e0d052aef69bc166d))


### Bug Fixes

* **archive:** adopt updater-support beta.11 and harden protocol ([#227](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/227)) ([2800166](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/280016624924ec517a2e1eef3e2f343597e965e0))
* harden archive identity checks and prospective inspection ([#207](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/207)) ([3f5a7b6](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/3f5a7b6e0be704b056cf5de49a7acc44fb38ba2d))
* **locking:** finalize auto locks, multisite table, and bulk settle ([f90c569](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f90c569b63c7c63d0ece19c160d591e8fd5c8c03)), closes [#215](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/215) [#203](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/203)
* resolve version, cron filesystem, and native edge cases ([#218](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/218)) ([51f8d94](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/51f8d948dbb29beae36a62c4ae01f0ee2e5b4cbb))
* **runtime:** enforce activation entrypoint containment ([#230](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/230)) ([ded50e7](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ded50e7c90d341c9af99042ac77b56b0d58d8a7a))


### Performance

* streamline runtime startup, custody, and cleanup ([#228](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/228)) ([c46c786](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/c46c786677e69f69eac1c2afdf770bb3b938d753))

## [1.0.0-beta.22](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.21...v1.0.0-beta.22) (2026-11-21)


### Features

* **native:** offer one exact release for this request ([#198](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/198)) ([3dea488](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/3dea488116d83ebef2bb5241f40ef071d8d14869))

## [1.0.0-beta.21](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.20...v1.0.0-beta.21) (2026-11-17)


### Features

* **archive:** adopt shared package folder names ([#191](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/191)) ([25191f2](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/25191f262200b54325711348162f16a500060d23))
* **native:** retain the last update outcome per package ([#187](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/187)) ([e5371fd](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e5371fdf66f5a3410cfe2d4a92c965eb5b7cf615))
* **releases:** report skipped release candidates ([#190](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/190)) ([c807f20](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/c807f202a2962d0ed177cff064fa38bd7b6e3ec6))

## [1.0.0-beta.20](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.19...v1.0.0-beta.20) (2026-11-17)


### Features

* **native:** refuse to overwrite a version-control working copy ([#185](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/185)) ([cd70732](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/cd707321facc7b40b0289b87f06e41a795a178c1))

## [1.0.0-beta.19](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.18...v1.0.0-beta.19) (2026-11-13)


### Features

* **native:** add a read-only release check that never offers ([#178](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/178)) ([0e71023](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0e710233abf7f280a0664b8439309c99f7409f1a))


### Bug Fixes

* **native:** apply update policy on every updater path ([#180](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/180)) ([a4e0a4f](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/a4e0a4fed82c8146137bb163ae420f5f5962746a))

## [1.0.0-beta.18](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.17...v1.0.0-beta.18) (2026-11-13)


### Features

* **github:** accept two-part stable release tags ([f216b19](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f216b19e62996df06e9b5703c206f661c5dcd84e)), closes [#154](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/154)
* **release-source:** adopt the shared failure-text screener ([#176](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/176)) ([f666cd4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/f666cd40eaa780046d3da7cf00a0b95f88cff7ec))
* **release-source:** carry a bounded rejection reason ([#157](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/157)) ([4b50a47](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4b50a47b21f2a7d58f54f487edc22f70b53ba310))
* **release-source:** carry a bounded rejection reason from inspection ([2c680b2](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/2c680b26132114ff990ffdf6a964f0626617ea20)), closes [#155](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/155)


### Bug Fixes

* **github:** filter two-part tags that normalise past the limit ([e6ba03e](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e6ba03e7aa02e3da74fb82d805429cd3b4aa1d9f)), closes [#154](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/154)
* **release-source:** accept absent Requires headers at inspection ([514d67d](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/514d67d4526ced780a4f92c6845c6715e9a4e630)), closes [#154](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/154)
* **release-source:** drop more unsafe rejection detail shapes ([fe22166](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/fe22166eaa9b9a042a764e0508b9e8c06c6dc3f6)), closes [#157](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/157)
* **release-source:** keep credentials out of rejection details ([15ea376](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/15ea37659b4a090d84bd57568c32329f8900baad)), closes [#155](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/155)
* **release-source:** keep rejection screening provider-neutral ([e4b3f62](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e4b3f62e4d1e3d096f340cb1cba35e35c49e3ea8)), closes [#155](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/155)
* **release-source:** screen both authorisation spellings in details ([fa8a160](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/fa8a160da4e3c6b0f424a9e9e0371e414561f0e3)), closes [#157](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/157)
* **release-source:** screen rejection details by shape, guard class map ([4539037](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4539037a9296602eb94af6c51df0d363995f475b)), closes [#155](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/155)

## [1.0.0-beta.17](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.16...v1.0.0-beta.17) (2026-11-12)


### Bug Fixes

* **native:** drop the update-check cache when a target refreshes ([#151](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/151)) ([ce7b18d](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ce7b18d4bd30893c0348be5711ed51c0402b4105))

## [1.0.0-beta.16](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.15...v1.0.0-beta.16) (2026-10-31)


### Bug Fixes

* **runtime:** admit guard-only declarations ([#148](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/148)) ([468ecc3](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/468ecc3afa62f23bb3a0711c1e328939e3c360ef))

## [1.0.0-beta.15](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.14...v1.0.0-beta.15) (2026-10-29)


### Features

* admit native update descriptors through host policy ([#143](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/143)) ([2c5c262](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/2c5c262e1626a420f4d238c261256febc3266630))

## [1.0.0-beta.14](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.13...v1.0.0-beta.14) (2026-10-26)


### Bug Fixes

* **github:** bound release commit lookup with SHA-only responses ([#141](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/141)) ([03f9028](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/03f9028f0c38102bb87f82b1c4d14cca0f322478))

## [1.0.0-beta.13](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.12...v1.0.0-beta.13) (2026-10-25)


### Bug Fixes

* preserve failures on the stock theme update screen ([#132](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/132)) ([9bd34f4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/9bd34f41f2316685c61cbecbb53b0b04ec223109))

## [1.0.0-beta.12](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.11...v1.0.0-beta.12) (2026-10-16)


### Features

* fence release operations and retain native mutation ownership ([#130](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/130)) ([58fa422](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/58fa422ca89201b12a577f9dcb9d0ef1f18122e1))

## [1.0.0-beta.11](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.10...v1.0.0-beta.11) (2026-10-14)


### Performance

* **native:** publish verified archive and completion reuse ([#127](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/127)) ([a1a0a3c](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/a1a0a3cb87f8180cc8e2a2791e6dedbbe3177c3f))

## [1.0.0-beta.10](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.9...v1.0.0-beta.10) (2026-10-12)


### Features

* expose bounded observations for actual release checks ([#116](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/116)) ([0c23f20](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0c23f201f4b292a6e7cc33589ffe89eb8ef5567b))

## [1.0.0-beta.9](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v1.0.0-beta.8...v1.0.0-beta.9) (2026-09-27)


### Bug Fixes

* enforce level-8 analysis for GitHub release service ([#69](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/69)) ([528a682](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/528a682aa3f5f1f19ba9528f7f0813f93dd908d2))
* enforce level-8 analysis for native package updater ([#71](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/71)) ([6f42683](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6f42683660c4d70e066f1ea4b71aac596f8cd0e8))

## [1.0.0-beta.8](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.8...v1.0.0-beta.8) (2026-09-23)


### ⚠ BREAKING CHANGES

* adopt Support snake_case archive API ([#63](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/63))

### Code Refactoring

* adopt Support snake_case archive API ([#63](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/63)) ([e97fb24](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e97fb24b2d04d2ee59ea4f31e2cd97b4d5ee00c2))

## [0.1.0-beta.8](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.7...v0.1.0-beta.8) (2026-09-22)


### Bug Fixes

* **release:** accept SemVer prerelease transitions ([#58](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/58)) ([cc514d8](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/cc514d8da00c96732c8b479f48e0b1c73badeeb3))

## [0.1.0-beta.7](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.6...v0.1.0-beta.7) (2026-09-18)


### ⚠ BREAKING CHANGES

* retire pre-protocol-4 compatibility ([#55](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/55))

### Code Refactoring

* retire pre-protocol-4 compatibility ([#55](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/55)) ([639df03](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/639df0352b3598ca7fadfd4035aeab10986e42d6))

## [0.1.0-beta.6](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.5...v0.1.0-beta.6) (2026-09-10)


### Features

* harden updater safety, runtime architecture, and quality ([cc4673c](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/cc4673c09da1b8a12bf15cc3c1893e7de86e1b08))

## [0.1.0-beta.5](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.4...v0.1.0-beta.5) (2026-09-09)


### Bug Fixes

* **review:** pin upstream skill refresh to commit ([323d55b](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/323d55b329c76036659dfd9fd7d85f864137a074))

## [0.1.0-beta.4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.3...v0.1.0-beta.4) (2026-09-06)


### Bug Fixes

* restore exact native offer release identity ([4964a12](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4964a12971e2c8cfc188badbba27822bc70d9896))
* restore exact native offer release identity ([be8bf2b](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/be8bf2b77e0789e20bfe212feaa008c16b66a381))
* stop native discovery after provider failures ([b325c6e](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/b325c6ea9cc9541a1e6ca706f8c312e2ef1fcf02))
* stop native discovery after provider failures ([5081315](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/50813151c57f5b7d4185b8fd5b84b4a0c22293f0))

## [0.1.0-beta.3](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.2...v0.1.0-beta.3) (2026-09-06)


### Features

* add request-local release management API ([6842a8b](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6842a8b02efe9fe5a1caa8f732d4bcfe339ee6bb))
* add request-local release management API ([ae18d4a](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ae18d4a7ec733ed5a81569332fb84bc0a3160782))
* introduce selected provider-neutral updater runtime ([3f4069e](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/3f4069e4222df523203d59ef7c442db2f43edd6a))
* introduce selected provider-neutral updater runtime ([a5ad947](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/a5ad94718ed431ad4273a9f27583028474f5a811))


### Bug Fixes

* close public runtime contract gaps ([4e96dca](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4e96dca58a9ac7196a9ac1dfc03bf8a5873fcba4))
* make runtime probes portable ([2a299eb](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/2a299eb3eb40ab9c5bf48d5d8a319258507cde7a))
* preserve broker provenance on Windows ([51357a4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/51357a4eb003a93aca463a6a9bd20ed743b6a499))
* preserve release cleanup and filesystem readiness ([6401635](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6401635c8368055809b6e813e8061a045045b952))
* preserve runtime bytes across platforms ([d2e1810](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/d2e1810afa6964887dad9808acbd03f14456d4b3))
* preserve runtime recovery and WordPress portability ([614b83a](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/614b83aed3e38bf7df54cc5e5612074e83db49ad))
* require authentic runtime broker ([0037f37](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0037f377746b06972931b33c42a7bff2ce05b27b))
* resolve plugin mappings and isolate MySQL proof transport ([2f68609](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/2f6860961ca202dc04727e461a8f9129cc7fe3f0))
* verify broker package provenance ([c000cbc](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/c000cbc17bd45af0d48b8924e636e1a9351b545c))
* verify first broker origin ([932c1df](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/932c1df6f6f3d716478b870ac1b3fd29c59e3dab))


### Performance

* reuse verified broker provenance ([0d550c2](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0d550c2d0706a8202ef297f3343d004a03cc0b33))
* reuse verified native discovery within a request ([d854874](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/d854874a2e0d1b1485ae6db8df9f4b4ab0585807))

## [0.1.0-beta.2](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/compare/v0.1.0-beta.1...v0.1.0-beta.2) (2026-09-02)


### Bug Fixes

* **github:** keep missing asset failures generic ([d2296ca](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/d2296ca950bf3c2fe46771ac52e3c63d3b637b57))
* **github:** keep stale candidate failures generic ([7b81459](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/7b814596f917df687616ed7403958f85480d3edf))
* **github:** preserve typed release read failures ([0837229](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/0837229cf435c1643401a0a7561513e541d48180))
* **github:** preserve typed release read failures ([8058377](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/8058377d48f6d68ff221ee6f8321af7ed26ce3bd))

## 0.1.0-beta.1 (2026-09-01)


### Features

* add concrete GitHub composition root ([38f29a3](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/38f29a32ca182c7acde496ecf3e2c60f3f66d906))
* add prospective GitHub release custody ([320fb89](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/320fb89e1a93813907419cecab7e05892b6d9419))
* add provider-neutral WordPress release updater ([bedbed4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/bedbed4d864c2197a4d5ecaf18566f61dfa7abca))
* preserve Core artifact handoff ([78e97b6](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/78e97b67b9fd86e5ce005caa7254d627061ddbc4))
* preserve prospective release inspection ([4bd08f9](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4bd08f9cad85fdcdaa1fe215317e166f0d83648d))


### Bug Fixes

* accept two-part WordPress runtime versions ([51c8b3c](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/51c8b3ca498230280bda8f612232806b56815fa1))
* align core proof repository fixture ([ef8e0bb](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/ef8e0bb69d4f78931e9d8427ee0c0e648a4a2de9))
* align updater status projection ([90c9f41](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/90c9f41db68e924326cd1e7612692eaad6c2ea4d))
* bind GitHub locator to repository identity ([c9d4dba](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/c9d4dbada992e7e7fab76f78de8cb3592e3c8386))
* **core:** reject unverified core artifact handoffs ([15ede57](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/15ede579012b503ccbd4e05e41c4f99719d0b02d))
* **core:** reject unverified core artifact handoffs ([dd693a9](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/dd693a9eec64c17369b0eacd9c1bb5a8794b78a3))
* distinguish successful updater status ([4af38e7](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4af38e73ac8ab079dd36118f1f5e7f3d3f401929))
* **github:** bind release fetches to repository identity ([e204864](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/e204864e5b10b28c98051a302c90f53438f106de))
* **github:** bind release fetches to repository identity ([197f3f4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/197f3f413e88a5bf779167e3aa5651a051603aa5))
* harden selected runtime updater status ([2248f87](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/2248f87398f9bbad4edf45cef59f8b8db9a34c79))
* refresh runtime content identity ([4bf99b4](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/4bf99b4e161bbf9ae2d673bd63c98f451e269d55))
* reject stale release tokens ([c70f3f9](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/c70f3f9ea02f6626772f7a5e1ddc9151b77d4c16))
* **release:** address exact publisher review ([17b238a](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/17b238ad27ab2a83b104205027bcdc2d37c22649))
* **test:** harden disposable WordPress proof inputs ([6f36b54](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/6f36b5497ab0219a59637eaf385fcd54a1b69872))
* verify runtime copy content identity ([d2f00ff](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/commit/d2f00ffe647dc78e910b26281e97190ba7f0d7d8))

## [Unreleased]

This public source lineage begins with the first `v0.1.0-beta.1` prerelease.
Earlier development material is intentionally not part of this repository.
