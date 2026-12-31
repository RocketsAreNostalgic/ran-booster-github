![RAN Booster GitHub Provider — First-party GitHub provider implementation for RAN Booster.](docs/assets/banner-1544x500.png)

# RAN Booster GitHub Provider

**Overview** · Rockets Are Nostalgic

---

This is the PHP library that connects [Booster](https://github.com/RocketsAreNostalgic/ran-booster) to GitHub.

**It isn't a WordPress plugin.** It comes with Booster, so there's nothing to install or turn on. To connect your site to GitHub, read [Connect GitHub](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/guide/04-github.md).

The rest of this page is for developers who maintain Booster, or want to see how a provider is built. A provider is the part of Booster that talks to one Git host.

## What does it do?

- **Finds repositories**, branches, and folders, and checks that a token can read them.
- **Prepares the download** for a branch, tag, or commit.
- **Checks incoming webhooks**, and adds, tests, and removes them on GitHub.
- **Lists releases**, and finds the ZIP that belongs to one. Booster downloads and checks the ZIP itself.
- **Explains failures**, with a fixed reason for each one, and never GitHub's own error text.

It gets no special treatment. It uses the same public interfaces as any other provider, and Booster stores the tokens, decides what's allowed, and does the updating.

## What you need

You need PHP 8.3 or newer, WordPress 7.0 or newer, and a Booster with exactly Provider API 17.

**Use the version that comes with your Booster.** Don't replace the files inside an installed copy.

To use it in your own plugin, get it from GitHub with Composer, and name an exact version from [Releases](https://github.com/RocketsAreNostalgic/ran-booster-github/releases). [Using the library](docs/using-the-library.md) explains how, and how to replace Booster's GitHub support with your own.

## What does it look like?

Booster creates the provider like this. Creating it doesn't read a token or contact GitHub:

```php
use RAN\BoosterGitHubProvider\V1\GitHubProvider;

$provider = GitHubProvider::create(
	$credentials,
	$delivery_evidence,
	$registration_context->operation_allowed( ... ),
	$registration_context->maximum_artifact_bytes( ... )
);
```

Booster supplies all four values when it builds a provider. [Using the library](docs/using-the-library.md#construct-the-provider) shows the whole function, and says what each value is for.

## Where next

| If you want to | Start here |
| --- | --- |
| Use this library in your own plugin | [Using the library](docs/using-the-library.md) |
| See what each GitHub error becomes in Booster | [Failure reporting](docs/failure-reporting.md) and [Release listing failures](docs/release-list-failures.md) |
| Build a provider for another Git host | [Git providers](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/01-git-providers.md) |
| Ask a question or report a bug | [Support](https://github.com/RocketsAreNostalgic/.github/blob/main/SUPPORT.md) |
| Report a security problem | [Security](SECURITY.md), in private |
| Suggest a change | [Contributing](CONTRIBUTING.md) |
| See how a version is released | [Releasing](RELEASING.md) |

## License

Licensed under [GPL-2.0-or-later](LICENSE). That doesn't cover the Rockets Are Nostalgic™ and RAN Booster™ names and logos, which are our trademarks. This project is independent, and isn't affiliated with or endorsed by WordPress or GitHub. See [Notices](NOTICE.md).
