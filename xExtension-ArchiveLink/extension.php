<?php

declare(strict_types=1);

final class ArchiveLinkExtension extends Minz_Extension {

	/** Verfügbare Spiegel-Domains von archive.today (alle zeigen auf denselben Bestand). */
	public const MIRRORS = [
		'archive.is',
		'archive.ph',
		'archive.today',
		'archive.md',
		'archive.li',
		'archive.vn',
	];

	private const DEFAULT_MIRROR = 'archive.is';

	/** Vorgabeliste, solange der Nutzer noch nichts konfiguriert hat. */
	private const DEFAULT_DOMAINS = [
		'nytimes.com',
		'wsj.com',
		'faz.net',
		'zeit.de',
		'sueddeutsche.de',
	];

	public function init(): void {
		$this->registerHook('entry_before_insert', [$this, 'addArchiveLink']);
	}

	/** Konfigurationsseite: Spiegel-Domain und Domainliste speichern. */
	public function handleConfigureAction(): void {
		if (Minz_Request::isPost()) {
			$mirror = Minz_Request::paramString('archivelink_mirror');
			if (!in_array($mirror, self::MIRRORS, true)) {
				$mirror = self::DEFAULT_MIRROR;
			}
			$domains = self::parseDomainList(Minz_Request::paramString('archivelink_domains', true));

			FreshRSS_Context::userConf()->_attribute('archivelink_mirror', $mirror);
			FreshRSS_Context::userConf()->_attribute('archivelink_domains', $domains);
			FreshRSS_Context::userConf()->save();
		}
	}

	/**
	 * Freitext (eine Domain pro Zeile, Kommas ebenfalls erlaubt) in eine
	 * bereinigte Domainliste umwandeln. Toleriert eingefügte URLs und "www.".
	 * @return list<string>
	 */
	public static function parseDomainList(string $raw): array {
		$parts = preg_split('/[\s,]+/', $raw) ?: [];
		$domains = [];
		foreach ($parts as $part) {
			$part = strtolower(trim($part));
			if ($part === '') {
				continue;
			}
			// Falls eine komplette URL eingefügt wurde: nur den Host behalten
			if (str_contains($part, '://')) {
				$part = parse_url($part, PHP_URL_HOST) ?: '';
			}
			// Pfadreste und führendes www. entfernen
			$part = explode('/', $part)[0];
			$part = preg_replace('/^www\./', '', $part) ?? $part;
			if ($part !== '' && str_contains($part, '.')) {
				$domains[] = $part;
			}
		}
		return array_values(array_unique($domains));
	}

	/** Aktuell konfigurierte Spiegel-Domain (mit Fallback). */
	public function mirror(): string {
		$mirror = FreshRSS_Context::userConf()->attributeString('archivelink_mirror');
		return in_array($mirror, self::MIRRORS, true) ? $mirror : self::DEFAULT_MIRROR;
	}

	/**
	 * Aktuell konfigurierte Domainliste. Solange nie gespeichert wurde,
	 * gilt die Vorgabeliste; eine bewusst leer gespeicherte Liste bleibt leer
	 * (Extension ist dann faktisch inaktiv).
	 * @return list<string>
	 */
	public function domains(): array {
		$domains = FreshRSS_Context::userConf()->attributeArray('archivelink_domains');
		if ($domains === null) {
			return self::DEFAULT_DOMAINS;
		}
		return array_values(array_filter($domains, 'is_string'));
	}

	/**
	 * Wird beim Abruf neuer Artikel aufgerufen, bevor der Eintrag
	 * in die Datenbank geschrieben wird.
	 */
	public function addArchiveLink(FreshRSS_Entry $entry): FreshRSS_Entry {
		$link = $entry->link();
		$host = parse_url($link, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return $entry;
		}
		$host = preg_replace('/^www\./i', '', strtolower($host)) ?? $host;

		foreach ($this->domains() as $domain) {
			if ($host === $domain || str_ends_with($host, '.' . $domain)) {
				$mirror = $this->mirror();
				$archiveUrl = 'https://' . $mirror . '/newest/' . $link;
				$html = '<p>🗄 <a href="' . htmlspecialchars($archiveUrl, ENT_QUOTES, 'UTF-8')
					. '" rel="noreferrer">' . $mirror . ' (neuester Snapshot)</a></p>';
				$entry->_content($html . $entry->content());
				break;
			}
		}
		return $entry;
	}
}
