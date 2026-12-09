<?php

class BusinessPress_WAF {

	public function __construct() {

		// If a phrase starts with / it means it only triggers if it's the start of the request URL or requested from a folder, but it will work if used in query string without /
		// This way you can search for .ssh or phpmyadmin in articles using site.com/?s=phpmyadmin and not get banned
		// TODO: What if I search for phpmyadmin in bbPress ? site.com/support/search/phpmyadmin
		$rules = array(
			'/.env',
			'/.github/COMMIT_EDITMSG',
			'/.github/config',
			'/.github/description',
			'/.github/HEAD',
			'/.github/index',
			'/.github/workflows',
			'/.ssh',
			'/boot.ini',
			'/data/admin/allowurl.txt',
			'etc/passwd',
			'/ftpsync.settings',
			' onerror=',
			' onload=',
			'/phpMyAdmin/server_import.php',
			'/phpmyadmin/scripts/setup.php',
			'ueditor/net/controller.ashx',
			'/win.ini',
			'/wp-config.php',
			's=/admin/index/dologin',
		);

		$match = false;

		foreach( $rules AS $rule ) {
			if(
				stripos( $_SERVER['REQUEST_URI'], $rule ) !== false ||
				stripos( $_SERVER['REQUEST_URI'], urlencode($rule) ) !== false ||
				stripos( $_SERVER['REQUEST_URI'], urlencode( urlencode($rule) ) ) !== false ||
				stripos( $_SERVER['REQUEST_URI'], urlencode( urlencode( urlencode($rule) ) ) ) !== false
			) {
				$match = $rule;
			}
		}

		if ( ! $match && ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$match = self::match_patterns( $_SERVER['REQUEST_URI'] );
		}

		// Requests like:
		// /?s=/index/%5Cthink%5Capp/invokefunction&function=call_user_func_array&vars[0]=file_put_contents&vars[1][]=xml1.php&vars[1][]=%3C?php%20@eval(_POST[terry]);print(md5(123));?%3E
		if( !empty($_GET['function']) && $_GET['function'] == 'call_user_func_array' ) {
			if( !empty($_GET['vars']) ) {
				$vars = json_encode($_GET['vars']);
				foreach( array(
					'eval',
					'file_put_contents',
				) AS $keyword ) {
					if( stripos( $vars, $keyword ) !== false ) {
						$match = 'call_user_func_array with '.$keyword;
					}
				}
			}
		}

		if ( ! empty( $_POST['rest_route' ] ) ) {
			$match = 'Obfuscated REST API request to: '.$_POST['rest_route'];
		}

		if( $match ) {
			FV_Fail2ban()->write_to_log( 'WAF - ' . $match . ' request - ' . $_SERVER['REQUEST_URI'] );
			exit;
		}
	}

	/**
	 * Check the request URL against the attack patterns.
	 *
	 * The URL is decoded (up to 3 times, as scanners double-encode) and split into path and query string.
	 * Path rules are anchored to the start of the path or to a full folder/file name, so that broken links
	 * inside the post content like /2011/04/ http:/www.sfgate.com/cgi-bin/article.cgi do not match.
	 *
	 * The SQL injection and path traversal rules also check the query string, but never the search
	 * keyword (s=), so that people can search the site for things like "union select".
	 *
	 * @param string $uri The request URI.
	 *
	 * @return string|false Name of the matched rule with the matching part of the URL, or false.
	 */
	public static function match_patterns( $uri ) {
		$parts = explode( '?', $uri, 2 );

		$path  = self::decode( $parts[0] );
		$query = '';
		if ( ! empty( $parts[1] ) ) {
			// Remove the search keyword before decoding.
			$query = self::decode( preg_replace( '~(^|&)s=[^&]*~', '', $parts[1] ) );
		}

		$path_rules = array(
			// Like /.git/config, /.aws/credentials, /.svn/wc.db, /.DS_Store, /.git.zip, also in sub-folders like /2009/.git/config
			// The /.github/ folder is not included as AI agents look for /.github/AGENTS.md
			'Hidden file or repository' => '#/\.(git|svn|hg|bzr|aws|ssh|idea|vscode|docker|m2|circleci|DS_Store|git-credentials|gitmodules|gitconfig|htpasswd|npmrc|bash_history|gitlab-ci\.yml|travis\.yml)(/|\.|~|$)#i',

			// Specific enough to match anywhere in the path
			'Exploit' => '#/(vendor/phpunit/|_ignition/|_profiler/|ALFA_DATA|alfacgiapi|\.well-knownold)|eval-stdin\.php#i',

			// Generic folder names, so only at the start of the path
			'Exploit CGI' => '#^/(cgi-bin/php|php-cgi)#i',

			// Webshell file names, like /alfa-rex.php7, /wp-content/plugins/hellopress/wp_filemanager.php
			'Webshell' => '#/(alfa[\w-]*|wp_filemanager|tinyfilemanager|webshell|wso\d*|c99|r57|b374k|this_is_a_new_hello_world)\.ph(p\d?|tml)$#i',

			'Config file' => '#' . implode( '|', array(
				'^/(config|secrets|credentials)\.ya?ml$',
				'^/(credentials|settings)\.xml$',
				'^/config/(database|secrets)\.yml$',
				// Magento
				'^/([\w-]+/)?app/etc/(local\.xml|env\.php)$',
				// PrestaShop
				'^/([\w-]+/)?modules/[\w-]+/config\.xml$',
				// Like /configuration.php.bak, /config.php~ or /xdman/config/config.php.bk
				'/(configuration|config|settings|database|db|local)\.php(\.(bak|old|save|swp|orig|backup|bk|txt|dist)|[~_])$',
			) ) . '#i',

			// Only the full folder name, so /phpmyadmin/ matches, but /phpmyadmin-tutorial or /tag/phpmyadmin does not
			// We do not include /autodiscover/ as Outlook uses it to configure e-mail accounts for the domain.
			'Admin panel of other system' => '#' . implode( '|', array(
				'^/(phpmyadmin\d*|pma|myadmin|adminer)(/|$)',
				'^/adminer[\d.-]*\.php$',
				// Joomla
				'^/administrator/(manifests|components)/',
				'^/components/com_',
				// But not /cgi-bin/patentlyo/about.html as some AI crawlers guess such URLs
				'^/cgi-bin/(?!.*\.html?$)',
				'^/(solr|actuator|owa|ecp|boaform|druid|geoserver|jmx-console)/',
				'^/HNAP1(/|$)',
				'^/manager/html',
				'^/telescope/(requests|api)',
			) ) . '#i',
		);

		$any_rules = array(
			// Like ?platform=hootsuite' AND EXTRACTVALUE(5967,CONCAT(0x5c,... or ?orderby=(SELECT 42 FROM (SELECT(SLEEP(7)))test)
			'SQL injection' => '#union(\s|/\*.*?\*/)+(all(\s|/\*.*?\*/)+)?select[\s(/]|sleep\s*\(\s*\d|extractvalue\s*\(|updatexml\s*\(|waitfor\s+delay\s|benchmark\s*\(\s*\d|information_schema\.|concat\s*\(\s*0x#i',

			// Like ?pagename=templates/../../wp-links-opml or /cgi-bin/php?-d allow_url_include=on -d auto_prepend_file=php://input
			// Only ../ as a full folder name, as /.../ is a truncated link
			'Path traversal or code injection' => '#(^|[/=\\\\])\.\.[/\\\\]|/proc/self/|php://(input|filter)|\$\{jndi:|<\?php|allow_url_include|auto_prepend_file#i',
		);

		foreach ( $path_rules as $name => $regex ) {
			if ( preg_match( $regex, $path, $m ) ) {
				return $name . ' (' . $m[0] . ')';
			}
		}

		foreach ( $any_rules as $name => $regex ) {
			if ( preg_match( $regex, $path, $m ) || $query && preg_match( $regex, $query, $m ) ) {
				return $name . ' (' . $m[0] . ')';
			}
		}

		return false;
	}

	/**
	 * Decode the URL up to 3 times as the scanners like to double-encode.
	 *
	 * @param string $str The string to decode.
	 *
	 * @return string The decoded string.
	 */
	private static function decode( $str ) {
		for ( $i = 0; $i < 3; $i++ ) {
			$decoded = urldecode( $str );
			if ( $decoded === $str ) {
				break;
			}
			$str = $decoded;
		}

		return $str;
	}

}

new BusinessPress_WAF();
