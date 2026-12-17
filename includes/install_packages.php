<?php

use Bitweaver\BitDb;
use Bitweaver\Users\RolePermUser;

/**
 * @version $Header$
 * @package install
 * @subpackage functions
 *
 * @copyright (c) 2002-2003, Luis Argerich, Garland Foster, Eduardo Polidor, et. al.
 * All Rights Reserved. See below for details and a complete list of authors.
 * Licensed under the GNU LESSER GENERAL PUBLIC LICENSE. See http://www.gnu.org/copyleft/lesser.html for details.
 */

/**
 * we set this variable since || admin >> kernel >> packages || uses this file as well
 */
if( !isset( $step ) ) {
	$step = NULL;
}

// set the maximum execution time to very high
ini_set( "max_execution_time", "86400" );

// assign next step in installation process
$gBitSmarty->assign( 'next_step', $step );

// pass all package data to template
$schema = $gBitInstaller->mPackages;
ksort( $schema );
$gBitSmarty->assign( 'schema', $schema );

// confirm that we have all the admin data in the session before proceeding
if( !empty( $_REQUEST['packages'] ) && in_array( 'users', $_REQUEST['packages'] ) && ( empty( $_SESSION['login'] ) || empty( $_SESSION['password'] ) || empty( $_SESSION['email'] ) ) ) {
	// we have lost our session password and we are not installed
	header( 'Location: '.INSTALL_PKG_URL.'install.php?step=1' );
	die;
}

if( !empty( $_REQUEST['cancel'] ) ) {
	header( 'Location: '.INSTALL_PKG_URL.'install.php?step='.( $step + 1 ) );
} elseif( !empty( $_REQUEST['packages'] ) && is_array( $_REQUEST['packages'] ) && !empty( $_REQUEST['method'] ) && !empty( $_REQUEST['submit_packages'] ) ) {
	// shorthand for the actions we are supposed to perform during an unistall or re-install
	$removeActions = !empty( $_REQUEST['remove_actions'] ) ? $_REQUEST['remove_actions'] : [];

	// Override reinstall/uninstall flag
	if ( $_REQUEST['submit_packages'] == 'Install Packages' ) $_REQUEST['method'] = 'install';
	// make sure that required pkgs are only present when we are installing
	if(( $method = ( $_REQUEST['method'] )) == 'install' && !$_SESSION['first_install'] ) {
		// make sure no required packages are included in this list
		foreach( array_keys( $gBitInstaller->mPackages ) as $package ) {
			if( in_array( $package, $_REQUEST['packages'] ) && !empty( $gBitInstaller->mPackages[$package]['required'] )) {
				$gBitSmarty->assign( 'warning', "Something unexpected has happened: One of the required packages has appeared in the list of selected packages. This generally only happens if the installation is missing a core database table. Please contact the bitweaver developers team on how to proceed." );
				$method = FALSE;
			}
		}
	} elseif( $method != 'install' && empty( $removeActions ) ) {
		// we are un / reinstalling stuff but no actions have been selected
		$gBitSmarty->assign( 'warning', "You have selected to un / reinstall packages but have not selected any options. Please select at least one." );
		return FALSE;
	}

	// Removing a package takes away what the packages that require it are working from (contacts for accounts and
	// food, say). Stop unless those packages are being removed in the same run.
	if( $method != 'install' ) {
		$blocked = [];
		foreach( $_REQUEST['packages'] as $package ) {
			foreach( $gBitInstaller->mRequirements as $dependent => $needs ) {
				if( isset( $needs[$package] ) && $dependent != $package && !empty( $gBitInstaller->mPackages[$dependent]['installed'] ) && !in_array( $dependent, $_REQUEST['packages'] ) ) {
					$blocked[$package][] = $dependent;
				}
			}
		}
		if( $blocked ) {
			$messages = [];
			foreach( $blocked as $package => $dependents ) {
				$messages[] = $package.' is required by '.implode( ', ', $dependents );
			}
			$gBitSmarty->assign( 'warning', 'Nothing has been changed. Packages still in use by other installed packages cannot be removed: '.implode( '; ', $messages ).'. Remove those packages in the same run, or leave these in place.' );
			return FALSE;
		}
	}

	if( $gBitDbType == 'sybase' ) {
		// avoid database change messages
		ini_set('sybct.min_server_severity', '11');
	}

	// Share $gBitInstaller->mDb's own raw connection rather than opening a second, independent
	// one - a separate connection means a separate Firebird transaction, so nothing done through
	// it can ever be rolled back by a failure later in the sequence (steps 4+ below use
	// $gBitInstaller->mDb directly). That's exactly how a duplicate CONTACT_PARENT_ID_IDX survived
	// a failed reinstall as a committed hangover object instead of the whole cycle rolling back
	// together - a later step's fatal can't undo DDL an earlier step's own CompleteTrans() already
	// committed on a different connection. Sharing the connection means every StartTrans()/
	// CompleteTrans() pair below nests on the same ADODB transOff counter, so any RollbackTrans()
	// (or an uncaught fatal that never reaches a CompleteTrans() at all, closing the connection
	// with the transaction still open) rolls back everything done since the very first StartTrans().
	$gBitInstallDb = $gBitInstaller->mDb->mDb;

	if( !empty( $gDebug ) || !empty( $_REQUEST['debug'] ) ) {
		$gBitInstaller->mDb->debug(99);
		$gBitInstallDb->debug = 99;
	}

	// by now $method should be populated with something
	if( $gBitInstaller->mDb->isValid() && !empty( $method ) ) {
		if ( $_SESSION['first_install'] && $gBitDbType == 'firebird' ) {
// Leave commented for present, new installations on Firebird should use FB2.1.x and above which have an internal function library
//			$result = $gBitInstallDb->Execute( "DECLARE EXTERNAL FUNCTION LOWER CSTRING(80) RETURNS CSTRING(80) FREE_IT ENTRY_POINT 'IB_UDF_lower' MODULE_NAME 'ib_udf'" );
//			$result = $gBitInstallDb->Execute( "DECLARE EXTERNAL FUNCTION RAND RETURNS DOUBLE PRECISION BY VALUE ENTRY_POINT 'IB_UDF_rand' MODULE_NAME 'ib_udf'" );
		}

		$tablePrefix = $gBitInstaller->getTablePrefix();

		$dict = NewDataDictionary( $gBitInstallDb, 'firebird' );

		if( !$gBitInstaller->mDb->getCaseSensitivity() ) {
			// set nameQuote to blank
			$dict->connection->nameQuote = '';
		}

		// When using MySql and installing further packages after first install
		// check to see what storage engine in use, InnoDb or MyIsam,
		// so we don't end up with mixed table types.
		if( $gBitInstaller->isInstalled() ) {
			global $gBitDbType;
			if( preg_match( '/mysql/', $gBitDbType )) {
				$_SESSION['use_innodb'] = FALSE;
				$rs = $gBitDb->Execute("SHOW TABLE STATUS LIKE '%kernel_config'");
				while ( !$rs->EOF) {
					$row = $rs->GetRowAssoc(false);
					switch( isset( $row['Engine'] ) ? strtoupper( $row['Engine'] ) : strtoupper( $row['Type'] )) {
						case 'INNODB':
						case 'INNOBASE':
							$_SESSION['use_innodb'] = TRUE;
							break 2;
					}

					$rs->MoveNext();
				}
				$rs->Close();
			}
		}

		$sqlArray = [];

		//error_reporting( E_ALL );
		// packages are sorted alphabetically. but we really need a /etc/rc.d/rc.3 style loading precidence!
		// We perform several loops through mPackages due to foreign keys, and some packages may insert
		// value into other packages tables - typically users_permissions, bit_preferences, etc...
		sort( $_REQUEST['packages'] );

		// Need to unquote constraints. but this need replacing with a datadict function

		$gBitKernelDb = new BitDb();
		$gBitKernelDb->mType = $gBitDbType;

		// Genuine outermost transaction for the whole install/reinstall/uninstall cycle. Steps
		// 1-7 below each already call their own StartTrans()/CompleteTrans() pair on this same
		// shared connection - without this outer pair, each of those is itself the outermost
		// call (ADODB's transOff counter starts back at 0 between them), so each one commits for
		// real as soon as its own CompleteTrans() runs, regardless of what fails in a later step.
		// Wrapping everything in one more StartTrans() here makes all of those nest instead (each
		// inner CompleteTrans() just decrements transOff), so the *real* commit/rollback only
		// happens at the matching CompleteTrans() at the very end of this block - and a FailTrans()
		// (or a fatal that never even reaches that point, leaving the transaction open when the
		// connection closes) correctly takes the whole cycle down with it.
		$gBitInstallDb->StartTrans();

		// ---------------------- 1. ----------------------
		// let's generate all the tables's
		$gBitInstallDb->StartTrans();
		$uninstalledPackages = [];
		// get a list of packages to install maintained gScanOrder from mPackages
		foreach( array_keys( $gBitInstaller->mPackages ) as $p ) {
			if( in_array( $p, $_REQUEST['packages'] ) ) {
				$uninstalledPackages[] = $p;
			}
		}

		$maxLoop = count( $uninstalledPackages ) * count( $uninstalledPackages );

		$i = 0;
		$installedPackages = [];
		foreach( array_keys( $gBitInstaller->mPackages ) as $key ) {
			if( !empty( $gBitInstaller->mPackages[$key]['installed'] ) ) {
				array_push( $installedPackages, $key );
			}
		}

		do {
			$package = array_shift( $uninstalledPackages );
			$dependentPackages = (!empty( $gBitInstaller->mPackages[$package]['info']['dependencies'] ) ? explode( ',', $gBitInstaller->mPackages[$package]['info']['dependencies'] ) : []);
			$dependentsInstalled = array_intersect( $dependentPackages, $installedPackages );
			$dependentsUninstalled = array_intersect( $dependentPackages, $uninstalledPackages );
			if( !empty( $dependentPackages ) && (count( $dependentsUninstalled ) + count( $dependentsInstalled )) != count( $dependentPackages ) ) {
				// total dependents is not the same as what is/will be installed
				$failedcommands[] = 'Dependency Check Failure';
				$errors[] = 'Required package is missing: '.$package.' requires '.implode( ', ', $dependentPackages );
			} elseif( empty( $gBitInstaller->mPackages[$package]['requirements'] ) && count( $dependentsInstalled ) == count( $dependentPackages ) ) {
				unset( $build );
				// work out what we're going to do with this package
				if ( $method == 'install' && $_SESSION['first_install'] ) {
					$build = [ 'NEW' ];
				} elseif( $method == "install" && empty( $gBitInstaller->mPackages[$package]['installed'] )) {
					$build = [ 'NEW' ];
				} elseif( $method == "reinstall" && !empty( $gBitInstaller->mPackages[$package]['installed'] ) && in_array( 'tables', $removeActions )) {
					// only set $build if we want to reset the tables - this allows us to reset a package to it's starting values without deleting any content
					$build = [ 'REPLACE' ];
				} elseif( $method == "uninstall" && !empty( $gBitInstaller->mPackages[$package]['installed'] ) && in_array( 'tables', $removeActions )) {
					$build = [ 'DROP' ];
				}
				// If we use MySql and not DROP anything
				// set correct storage engine to use
				if( isset( $_SESSION['use_innodb'] ) && isset( $build ) &&  $build['0'] != 'DROP' ){
					$build = ( $_SESSION['use_innodb'] == true ) ? [ ...$build, 'MYSQL' => 'ENGINE=INNODB' ] : [ ...$build, 'MYSQL' => 'ENGINE=MYISAM' ];
				}
				// Install tables - $build is empty when we don't pick tables, when un / reinstalling packages
				if (!empty( $gBitInstaller->mPackages[$package]['tables'] ) && is_array( $gBitInstaller->mPackages[$package]['tables'] ) && !empty( $build )) {
					// schema_inc.php declares tables in CREATE order (a table referenced by another
					// table's FK is declared first, e.g. articles.article_status before articles.
					// articles itself) - correct for CREATE, but exactly backwards for DROP: Firebird
					// refuses to drop a table whose primary key is still used by a live FK elsewhere,
					// so an uninstall needs the FK-holding table dropped before the one it references.
					// Reverse the order for DROP only; CREATE/REPLACE keep the declared order.
					$tableNames = array_keys( $gBitInstaller->mPackages[$package]['tables'] );
					if( $build[0] == 'DROP' ) {
						$tableNames = array_reverse( $tableNames );
					}
					foreach ( $tableNames as $tableName ) {
						$completeTableName = $tablePrefix . $tableName;
						// in case prefix has backticks for schema
						$sql = $dict->CreateTableSQL( $completeTableName, $gBitInstaller->mPackages[$package]['tables'][$tableName], $build );
						for ( $sqlIdx = 0; $sqlIdx < count( $sql ); $sqlIdx++ ) {
							// raw CONSTRAINT text in schema_inc.php files is written with backticks,
							// but ADODB's own _genFields()/lens_ParseArgs() tokenizer already converts
							// them to double quotes internally while parsing the "CONSTRAINT '...'"
							// idiom (independent of nameQuote) - strip those quotes here rather than
							// backticks, which never survive to this point. This stack is always
							// Firebird/pdo (case-insensitive), so no identifier quoting is wanted at
							// all - not trusting $gBitKernelDb's mType/getCaseSensitivity() here (see
							// comment above), which doesn't reliably resolve in this spot.
							$sql[$sqlIdx] = str_replace( [ '`', '"' ], '', $sql[$sqlIdx] );
						}
						if ($sql) {
							// This connection has PDO::ERRMODE_EXCEPTION set, so a failed statement
							// throws rather than ExecuteSQLArray() returning false - deliberately left
							// uncaught: it should fatal and, since steps 1-8 all now share one
							// connection/transaction (see the $gBitInstallDb comment above), that fatal
							// rolls back the whole install cycle rather than leaving this table's
							// partial DDL committed on its own.
							$result = $dict->ExecuteSQLArray( $sql );
							if ($result <= 1) {
								$errors[] = 'Failed to create table ' . $completeTableName;
								$failedcommands[] = implode( " ", $sql );
							}
						}
					}
				}
				$installedPackages[] = $package;
			} else {
				// push dependent package on the end of uninstalled array
				array_push( $uninstalledPackages, $package );
			}

			$i++;
		} while ( !empty( $uninstalledPackages ) && $i < $maxLoop );

		if ($i > $maxLoop) {
			$errors[] = 'Infinite loop detected';
		}

		// ---------------------- 2. ----------------------
		// install additional constraints
		foreach ( array_keys( $gBitInstaller->mPackages ) as $package ) {
			if (in_array( $package, $_REQUEST['packages'] ) && ( $method == 'install' || $method == 'reinstall' )
				&& !empty( $gBitInstaller->mPackages[$package]['constraints'] ) && is_array( $gBitInstaller->mPackages[$package]['constraints'] )) {
				foreach ( array_keys( $gBitInstaller->mPackages[$package]['constraints'] ) as $tableName ) {
					$completeTableName = $tablePrefix . $tableName;
					foreach ( array_keys( $gBitInstaller->mPackages[$package]['constraints'][$tableName] ) as $constraintName ) {
						$sql = 'ALTER TABLE `' . $completeTableName . '` ADD CONSTRAINT `' . $constraintName . '` ' . $gBitInstaller->mPackages[$package]['constraints'][$tableName][$constraintName];
						// this one is plain PHP string concatenation (not routed through ADODB's
						// _genFields() tokenizer like the CreateTableSQL case above), so only
						// literal backticks are present here - no quotes to also strip
						$sql = str_replace( '`', '', $sql );
						$ret = $gBitInstallDb->Execute( $sql );
						if ($ret === false) {
							$errors[] = 'Failed to add constraint ' . $constraintName . ' to table ' . $completeTableName;
							$failedcommands[] = $sql;
						}
					}
				}
			}
		}

		// ---------------------- 3. ----------------------
		// let's generate all the indexes, and sequences
		foreach ( array_keys( $gBitInstaller->mPackages ) as $package ) {
			if (in_array( $package, $_REQUEST['packages'] )) {
				// set prefix
				$schemaQuote = strrpos( BIT_DB_PREFIX, '`' );
				$sequencePrefix = ( $schemaQuote ? substr( BIT_DB_PREFIX, $schemaQuote + 1 ) : BIT_DB_PREFIX );

				if ($method == 'install' || ( $method == 'reinstall' && in_array( 'tables', $removeActions ) )) {
					// Install Indexes
					if (isset( $gBitInstaller->mPackages[$package]['indexes'] ) && is_array( $gBitInstaller->mPackages[$package]['indexes'] )) {
						foreach ( array_keys( $gBitInstaller->mPackages[$package]['indexes'] ) as $tableIdx ) {
							$completeTableName = $sequencePrefix . $gBitInstaller->mPackages[$package]['indexes'][$tableIdx]['table'];

							$sql = $dict->CreateIndexSQL( $tableIdx, $completeTableName, $gBitInstaller->mPackages[$package]['indexes'][$tableIdx]['cols'], $gBitInstaller->mPackages[$package]['indexes'][$tableIdx]['opts'] );
							if ($sql) {
								// Same reasoning as table creation above: left uncaught deliberately,
								// so a duplicate index (a hangover from an earlier partial install)
								// fatals and rolls back the whole shared-connection transaction instead
								// of leaving this index's package half-installed.
								$result = $dict->ExecuteSQLArray( $sql );
								if ($result <= 1) {
									$errors[] = 'Failed to create index ' . $tableIdx . " on " . $completeTableName;
									$failedcommands[] = implode( " ", $sql );
								}
							}
						}
					}

					if ($method == 'reinstall' && in_array( 'tables', $removeActions )) {
						if (isset( $gBitInstaller->mPackages[$package]['sequences'] ) && is_array( $gBitInstaller->mPackages[$package]['sequences'] )) {
							foreach ( array_keys( $gBitInstaller->mPackages[$package]['sequences'] ) as $sequenceIdx ) {
								$sql = $gBitInstallDb->DropSequence( $sequencePrefix . $sequenceIdx );
								if (!$sql) {
									$errors[] = 'Failed to drop sequence ' . $sequencePrefix . $sequenceIdx;
									$failedcommands[] = "DROP SEQUENCE " . $sequencePrefix . $sequenceIdx;
								}
							}
						}
					}

					if (isset( $gBitInstaller->mPackages[$package]['sequences'] ) && is_array( $gBitInstaller->mPackages[$package]['sequences'] )) {
						// If we use InnoDB for MySql we need this to get sequence tables created correctly.
						if (isset( $_SESSION['use_innodb'] )) {
							$gBitInstallDb->_genSeqSQL = ( $_SESSION['use_innodb'] == true ) ? "create table %s (id int not null) ENGINE=INNODB" : "create table %s (id int not null) ENGINE=MYISAM";
						}
						foreach ( array_keys( $gBitInstaller->mPackages[$package]['sequences'] ) as $sequenceIdx ) {
							$sql = $gBitInstallDb->CreateSequence( $sequencePrefix . $sequenceIdx, $gBitInstaller->mPackages[$package]['sequences'][$sequenceIdx]['start'] );
							if (!$sql) {
								$errors[] = "Failed to create sequence $sequencePrefix$sequenceIdx";
								$failedcommands[] = "CREATE SEQUENCE " . $sequencePrefix . $sequenceIdx . " START " . $gBitInstaller->mPackages[$package]['sequences'][$sequenceIdx]['start'];
							}
						}
					}
				} elseif( $method == 'uninstall' && in_array( 'tables', $removeActions )) {
					if (isset( $gBitInstaller->mPackages[$package]['sequences'] ) && is_array( $gBitInstaller->mPackages[$package]['sequences'] )) {
						foreach ( array_keys( $gBitInstaller->mPackages[$package]['sequences'] ) as $sequenceIdx ) {
							$sql = $gBitInstallDb->DropSequence( $sequencePrefix . $sequenceIdx );
							if (!$sql) {
								$errors[] = 'Failed to drop sequence ' . $sequencePrefix . $sequenceIdx;
								$failedcommands[] = "DROP SEQUENCE " . $sequencePrefix . $sequenceIdx;
							}
						}
					}
				}
			}
		}
		$gBitInstallDb->CompleteTrans();
		// Force a reload of all our preferences
		$gBitInstaller->mPrefs = '';
		$gBitInstaller->loadConfig();

		// ---------------------- 4. ----------------------
		// manipulate the data in kernel_config
		$gBitInstaller->mDb->StartTrans();
		foreach ( array_keys( $gBitInstaller->mPackages ) as $package ) {
			if (in_array( $package, $_REQUEST['packages'] )) {
				// remove all the requested settings - this is a bit tricky and might require some more testing
				// Remove settings if requested
				if (in_array( 'settings', $removeActions )) {
					// get a list of permissions used by this package
					$query = "SELECT `perm_name` FROM `" . $tablePrefix . "users_permissions` WHERE `package`=?";
					$perms = $gBitInstaller->mDb->getCol( $query, [ $package ] );
					// we deal with liberty_content_permissions below
					$tables = [ 'users_role_permissions', 'users_permissions' ];
					foreach ( $tables as $table ) {
						foreach ( $perms as $perm ) {
							$delete = "
								DELETE FROM `" . $tablePrefix.$table."`
								WHERE `perm_name`=?";
							$ret = $gBitInstaller->mDb->query( $delete, [ $perm ] );
							if (!$ret) {
								$errors[] = "Error deleting permission ". $perm;
								$failedcommands[] = $delete." ".$perm;
							}
						}
					}

					// list of tables where we store package specific settings
					$tables = [ 'kernel_config' ];
					foreach( $tables as $table ) {
						$delete = "
							DELETE FROM `".$tablePrefix.$table."`
							WHERE `package`=? OR `config_name` LIKE ?";
						$ret = $gBitInstaller->mDb->query( $delete, [ $package, "$package%" ]);
						if (!$ret) {
							$errors[] = "Error deleting confgis for package ". $package;
							$failedcommands[] = $delete." ".$package;
						}
					}

					// registerSchemaDefault() lets a package's schema_inc.php seed
					// liberty_xref_group/liberty_xref_item rows (see mapper's 'general'/'layers'
					// groups) - those never get cleaned up here otherwise, so a reinstall's
					// defaults step (below) collides with its own leftover rows on the unique
					// (x_group, content_type_guid) / (item, content_type_guid, x_group) keys.
					// liberty_content_types is deliberately NOT included here - that table
					// predates liberty_xref and already has its own original, idempotent
					// registration path (LibertySystem::registerContentType(), called from each
					// package's bit_setup_inc.php - checks the DB before inserting). A package
					// declaring liberty_content_types rows in its own 'defaults' array as well is
					// a bug in that package (see contact's schema_inc.php history), not something
					// the installer should paper over generically for every package.
					// $gLibertySystem->mContentTypes is deliberately never loaded inside the
					// installer (loadContentTypes()'s own BIT_INSTALL guard), so the guid has to
					// come from actually instantiating the package's registered class(es) - same
					// mechanism step 6 below uses - and reading mContentTypeGuid straight off the
					// object; handler_package can differ from content_type_guid (e.g. stock's
					// stockassembly/stockcomponent), so the package name itself isn't safe to use.
					if( !empty( $gBitInstaller->mContentClasses[$package] ) ) {
						foreach( $gBitInstaller->mContentClasses[$package] as $key => $objectClass ) {
							$class = "\\Bitweaver\\".ucfirst( $package )."\\$key";
							$tempObject = new $class();
							if( empty( $tempObject->mContentTypeGuid ) ) {
								continue;
							}
							$xrefTables = [ 'liberty_xref_item', 'liberty_xref_group' ];
							foreach( $xrefTables as $table ) {
								$delete = "
									DELETE FROM `".$tablePrefix.$table."`
									WHERE `content_type_guid`=?";
								$ret = $gBitInstaller->mDb->query( $delete, [ $tempObject->mContentTypeGuid ] );
								if (!$ret) {
									$errors[] = "Error deleting $table for package ". $package;
									$failedcommands[] = $delete." ".$package;
								}
							}
						}
					}

					// Groups and items shared by all of a package's types are seeded on the package's own name as the
					// content type (stock's 'stock', shared by stockassembly and stockcomponent), which no class reports
					// as its guid, so remove those rows by the package name as well.
					foreach( [ 'liberty_xref_item', 'liberty_xref_group' ] as $table ) {
						$delete = "
							DELETE FROM `".$tablePrefix.$table."`
							WHERE `content_type_guid`=?";
						$ret = $gBitInstaller->mDb->query( $delete, [ $package ] );
						if (!$ret) {
							$errors[] = "Error deleting $table for package ". $package;
							$failedcommands[] = $delete." ".$package;
						}
					}
				}

				// now we can start removing content if requested
				// lots of foreach loops in here
				if( in_array( 'content', $removeActions ) ) {
					// $gLibertySystem->mContentTypes is empty during install (loadContentTypes()'s
					// own BIT_INSTALL guard - see the 'settings' cleanup above for the same issue),
					// so this foreach never ran and liberty_content_types rows were never cleaned
					// up here - leaving a leftover row for a reinstall's defaults step (below) to
					// collide with on its own INSERT (e.g. contact's 'contactperson'). Same fix as
					// 'settings': derive each content_type_guid from the package's registered
					// classes directly instead.
					foreach( $gBitInstaller->mContentClasses[$package] ?? [] as $key => $objectClass ) {
						$class = "\\Bitweaver\\".ucfirst( $package )."\\$key";
						$tempObject = new $class();
						if( !empty( $tempObject->mContentTypeGuid ) ) {
							// first we get a list of content_ids which we can use to scan various tables without content_type_guid column for data
							$query = "SELECT `content_id` FROM `".$tablePrefix."liberty_content` WHERE `content_type_guid`=?";
							$rmContentIds = $gBitInstaller->mDb->getCol( $query, [ $tempObject->mContentTypeGuid ]);

							// list of core tables where bitweaver might store relevant data
							// firstly, we delete using the content ids
							// order is important due to the constraints set in the schema
							// list of [table, column] pairs, not table=>column - liberty_content_links
							// needs cleaning on BOTH its own to_content_id and from_content_id columns,
							// which an associative array can't represent twice under the same table key
							// (found live: this used to carry a second, nonexistent 'liberty_content_
							// from_links' "table" - from_content_id is a column on liberty_content_links
							// itself, not a separate table - every real uninstall-with-content-removal
							// was hitting a "table unknown" error on it)
							$tables = [
								[ 'liberty_aliases',             'content_id' ],
								[ 'liberty_structures',          'content_id' ],
								[ 'liberty_content_hits',        'content_id' ],
								[ 'liberty_content_history',     'content_id' ],
								[ 'liberty_content_prefs',       'content_id' ],
								[ 'liberty_content_links',       'to_content_id' ],
								[ 'liberty_content_links',       'from_content_id' ],
								[ 'liberty_process_queue',       'content_id' ],
								[ 'liberty_content_permissions', 'content_id' ],
								[ 'users_favorites_map',         'favorite_content_id' ],
								// This table needs to be fixed to use content_id instead of page_id
								//[ 'liberty_copyrights',          'content_id' ],

								// liberty comments are tricky. should we remove comments linked to the content being deleted?
								// makes sense to me but only if boards are not installed - xing
								//[ 'liberty_comments',            'root_id' ],
							];
							foreach( $rmContentIds as $contentId ) {
								foreach( $tables as [ $table, $column ] ) {
									$delete = "
										DELETE FROM `".$tablePrefix.$table."`
										WHERE `$column`=?";
									$ret = $gBitInstaller->mDb->query( $delete, [ $contentId ]);
									if (!$ret) {
										$errors[] = "Error deleting from ". $tablePrefxi.$table;
										$failedcommands[] = $delete." ".$contentId;
									}
								}
							}
							// TODO: get a list of tables that have a liberty_content.content_id constraint and delete those entries that we can
							// remove the entries from liberty_content in the next step
							// one such example is stars and stars_history - we need to automagically recognise tables with such constraints.

							// TODO: we need an option to physically remove files from the server when we uninstall stuff like fisheye and treasury
							// i think we'll need to call the appropriate expunge function but i'm too tired to work out how or where to get that info from

							// secondly, we delete using the content type guid
							// order is important due to the constraints set in the schema
							$tables = [
								'liberty_content',
								'liberty_content_types',
							];
							foreach( $tables as $table ) {
								$delete = "
									DELETE FROM `".$tablePrefix.$table."`
									WHERE `content_type_guid`=?";
								$ret = $gBitInstaller->mDb->query( $delete, [ $tempObject->mContentTypeGuid ]);
								if (!$ret) {
									$errors[] = "Error deleting content type";
									$failedcommands[] = $delete." ".$tempObject->mContentTypeGuid;
								}
							}
						}
					}
				}

				// set installed packages active
				if( $method == 'install' || $method == 'reinstall' ) {
					// apparently we need to first remove the vaue from the database to make sure it's set
					$gBitSystem->storeConfig( 'package_'.$package , NULL );
					$gBitSystem->storeConfig( 'package_'.$package , 'y', $package );

					// Store version: prefer latest upgrade file, then schema-declared, then BITWEAVER_VERSION baseline
					if( $version = $gBitInstaller->getLatestUpgradeVersion( $package )) {
						$gBitSystem->storeVersion( $package, $version );
					} elseif( !empty( $gBitInstaller->mPackages[$package]['version'] )) {
						$gBitSystem->storeVersion( $package, $gBitInstaller->mPackages[$package]['version'] );
					} else {
						$gBitSystem->storeVersion( $package, BITWEAVER_VERSION );
					}

					$gBitInstaller->mPackages[ $package ]['installed'] = TRUE;
					$gBitInstaller->mPackages[ $package ]['active_switch'] = TRUE;
					// we'll default wiki to the home page
					if( defined( 'WIKI_PKG_NAME' ) && $package == WIKI_PKG_NAME && !$gBitSystem->isFeatureActive( 'bit_index' )) {
						$gBitSystem->storeConfig( "bit_index", WIKI_PKG_NAME, WIKI_PKG_NAME );
					}
				}
			}
		}

		// Tonnes of stuff has changed. Force a reload of all our preferences
		$gBitInstaller->mPrefs = '';
		$gBitInstaller->loadConfig();

		// Deliberately no "DELETE FROM kernel_config WHERE package=?" here. This used to run with whatever
		// $package the loop above last left behind - the last package in the list, so 'wiki' - and so wiped that
		// package's whole configuration (package_wiki included) on every install run, and for the packages being
		// installed would have removed the package_<name> / version rows stored a few lines up.
		// ---------------------- 5. ----------------------
		// run the defaults through afterwards so we can be sure all tables needed have been created
		foreach( array_keys( $gBitInstaller->mPackages ) as $package ) {
			if( !empty( $package )) {
				if( in_array( $package, $_REQUEST['packages'] ) || ( empty( $gBitInstaller->mPackages[$package]['installed'] ) && !empty( $gBitInstaller->mPackages[$package]['required'] ) ) ) {
					if( $method == 'install' || ( $method == 'reinstall' && in_array( 'settings', $removeActions ))) {
						// this list of installed packages is used to show newly installed packages
						if( !empty( $gBitInstaller->mPackages[$package]['defaults'] ) ) {
							foreach( $gBitInstaller->mPackages[$package]['defaults'] as $def ) {
								if( $gBitInstaller->mDb->mType == 'firebird' ) {
									$def = preg_replace( "/\\\'/", "''", $def );
								}
								$ret = $gBitInstaller->mDb->query( $def );
								if (!$ret) {
									$errors[] = "Error setting defaults";
									$failedcommands[] = $def;
								}
							}
						}
						if( !empty( $gBitInstaller->mPackages[$package]['default_prefs'] ) ) {
							foreach( $gBitInstaller->mPackages[$package]['default_prefs'] as $prefHash ) {
								$ret = $gBitInstaller->storeConfig( $prefHash['name'], $prefHash['value'], $prefHash['package']  );
							}
						}
					}
					// this is to list any processed packages
					$packageList[$method][] = $package;
				}
			}
		}
		$gBitInstaller->mDb->CompleteTrans();

		// ---------------------- 6. ----------------------
		// register all content types for installed packages
		foreach( $gBitInstaller->mContentClasses as $package => $classes ){
			if ( $gBitInstaller->isPackageInstalled( $package ) ){
				foreach ( $classes as $key => $objectClass ) {
					$class = "\\Bitweaver\\".ucfirst($package)."\\$key";
					$tempObject = new $class();
				}
			}
		}

		// ---------------------- 7. ----------------------
		// Do stuff that only applies during the first install
		$gBitInstaller->StartTrans();
		// Always update the global bitweaver_version to the current fork baseline
		$gBitSystem->storeVersion( NULL, BITWEAVER_VERSION );

		if( isset( $_SESSION['first_install'] ) && $_SESSION['first_install'] == TRUE ) {

			// Some packages have some special things to take care of here.
			foreach( $gBitInstaller->mInstallModules as $mod ) {
				$gBitThemes->storeModule( $mod );
			}

			// Set the default format to get quicktags and content storing working
			// Switched from TIKIWIKI to BITHTML for more modern default
			$plugin_file = LIBERTY_PKG_PATH.'plugins/format.bithtml.php';
			if( is_readable( $plugin_file ) ) {
				require_once( $plugin_file );
				// manually set the config format to avoid problems
				$gBitSystem->storeConfig( 'liberty_plugin_file_'.PLUGIN_GUID_BITHTML, $plugin_file, LIBERTY_PKG_NAME );
				$gBitSystem->storeConfig( 'liberty_plugin_status_'.PLUGIN_GUID_BITHTML, 'y', LIBERTY_PKG_NAME );
				$gBitSystem->storeConfig( 'default_format', PLUGIN_GUID_BITHTML, LIBERTY_PKG_NAME );
			}

			// Explicitly activate the default mime handler, same reasoning as bithtml above:
			// loadConfig() has its own BIT_INSTALL guard (kernel BitSystem.php) so getConfig()
			// never actually reads the DB during install - registerPlugin()'s auto_activate
			// path relies on getConfig() to decide whether to activate, and even when it does
			// fire, its own in-memory mPlugins update happens before the plugin is merged into
			// mPlugins, so it gets silently discarded regardless. Confirmed live: no file upload
			// works on a fresh install without this - mapper's datapump pump failed with "No
			// suitable verify function found" (LIBERTY_DEFAULT_MIME_HANDLER, whichever mime
			// plugin that resolves to per config_inc.php, never actually became active).
			global $gLibertySystem;
			if( !empty( $gLibertySystem->mPlugins[LIBERTY_DEFAULT_MIME_HANDLER] ) ) {
				$gLibertySystem->setActivePlugin( LIBERTY_DEFAULT_MIME_HANDLER );
			}

			// Installing users has some special things to take care of here and needs a separate check.
			if( in_array( 'users', $_REQUEST['packages'] ) ) {
				// Creating 'root' user has id=1. phpBB starts with user_id=2, so this is a hack to keep things in sync
				$storeHash = [
					'real_name' => 'Root',
					'login'     => 'root',
					'password'  => $_SESSION['password'],
					'email'     => 'root@localhost',
					'pass_due'  => false,
					'registration_ip' => $_SERVER['REMOTE_ADDR'],
					'user_id'   => ROOT_USER_ID,
				];
				// now let's set up some default data. Group_id's are hardcoded in users/schema_inc defaults
				$rootUser = new RolePermUser();
				if( $rootUser->store( $storeHash ) ) {
					$gBitUser->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."users_roles` (`user_id`, `role_id`, `role_name`,`role_desc`) VALUES ( ".ROOT_USER_ID.", 1, 'Administrators','Site operators')" );
					$rootUser->addUserToRole( ROOT_USER_ID, 1 );
				} else {
					\Bitweaver\vd( 'Errors in root user store:'.PHP_EOL );
					\Bitweaver\vd( $rootUser->mErrors );
				}
				$gBitSystem->storeConfig( 'user_class', '\Bitweaver\Users\RolePermUser', USERS_PKG_NAME );
				$gBitUser->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."users_roles` (`user_id`, `role_id`, `role_name`,`role_desc`) VALUES ( ".ROOT_USER_ID.", ".ANONYMOUS_TEAM_ID.", 'Anonymous','Public users not logged')" );
				$gBitUser->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."users_roles` (`user_id`, `role_id`, `role_name`,`role_desc`) VALUES ( ".ROOT_USER_ID.", 2, 'Editors','Site  Editors')" );
				$gBitUser->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."users_roles` (`user_id`, `role_id`, `role_name`,`role_desc`,`is_default`) VALUES ( ".ROOT_USER_ID.", 3, 'Registered', 'Users logged into the system', 'y')" );

				foreach( $gBitUser::LEVEL_ROLES as $level => $roleId ) {
					$gBitUser->assignLevelPermissions( $roleId, $level );
				}

				// Create 'Anonymous' user has id= -1 just like phpBB
				$storeHash = [
					'real_name'       => 'Guest',
					'login'           => 'guest',
					'password'        => $_SESSION['password'],
					'email'           => 'guest@localhost',
					'pass_due'        => false,
					'registration_ip' => $_SERVER['REMOTE_ADDR'],
					'user_id'         => ANONYMOUS_USER_ID,
					'default_role_id' => ANONYMOUS_TEAM_ID,
				];
				$anonUser = new RolePermUser();
				if( $anonUser->store( $storeHash ) ) {
					// Remove anonymous from registered group
					$regRoleId = $anonUser->roleExists( 'Registered', ROOT_USER_ID );
					$anonUser->removeUserFromRole( ANONYMOUS_USER_ID, $regRoleId );
					$anonUser->addUserToRole( ANONYMOUS_USER_ID, ANONYMOUS_TEAM_ID);
				}

				// Create 'Admin' user has id= 2
				$storeHash = [
					'real_name' => $_SESSION['real_name'],
					'login'     => $_SESSION['login'],
					'password'  => $_SESSION['password'],
					'email'     => $_SESSION['email'],
					'registration_ip' => $_SERVER['REMOTE_ADDR'],
					'user_id'   => 2,
					'pass_due'  => false,
				];
				$adminUser = new RolePermUser();
				if( $adminUser->store( $storeHash ) ) {
					// add user to admin role
					$adminUser->addUserToRole( $adminUser->mUserId, 1 );
					// set admin role as default
					$adminUser->storeUserDefaultRole( $adminUser->mUserId, 1 );

					// $adminUser is its own object, separate from the global $gBitUser - nothing
					// here ever logs the real admin into the actual session, so every later step
					// in this same first-install run (Cleanup, Settings, Content) was still acting
					// as whatever unauthenticated context $gBitUser started as. There's no login
					// prompt to fall back on either: install.php's own login-redirect only fires
					// once first_install is false, i.e. never during an active first-install run.
					$gBitUser->mUserId = $adminUser->mUserId;
					$gBitUser->mInfo   = $adminUser->mInfo;
					$gBitUser->loadPermissions( TRUE );
				} else {
					\Bitweaver\vd( $adminUser->mErrors ); die;
				}

				// kill admin info in $_SESSION
				unset( $_SESSION['real_name'] );
				unset( $_SESSION['login'] );
				unset( $_SESSION['password'] );
				unset( $_SESSION['email'] );
			}
		}

		// ---------------------- 8. ----------------------
		// woo! we're done with the installation bit - below here is some generic installer stuff
		$gBitSmarty->assign( 'next_step', $step + 1 );

		// display list of installed packages
		asort( $packageList );
		$gBitSmarty->assign( 'packageList', $packageList );

		// enter some log information to say we've initialised the system
		if( !empty( $failedcommands ) ) {
			$gBitSmarty->assign( 'errors', $errors);
			$gBitSmarty->assign( 'failedcommands', $failedcommands);
			$gBitInstaller->RollbackTrans();
		} else {
			$gBitInstaller->CompleteTrans();
		}

		// Matching CompleteTrans() for the outer StartTrans() above - this is the one that
		// actually commits or rolls back on the shared connection (all the StartTrans()/
		// CompleteTrans() pairs in between were nested inside this one). Whether it ends up
		// committing or rolling back is still driven by whatever ran between the two: a
		// RollbackTrans() anywhere above (including the one immediately preceding this) calls
		// FailTrans() first, which sticks regardless of nesting depth.
		$gBitInstallDb->CompleteTrans();

		// display the confirmation page
		$app = '_done';
	} else {
		// if we can't connect to the db, move back 2 steps
		header( "Location: ".$_SERVER['SCRIPT_NAME']."?step=".$step - 2 );
	}
} elseif( !empty( $_REQUEST['submit_packages'] ) ) {
	// No packages to install so just move to the next step.
	$gBitSmarty->assign( 'next_step', $step + 1 );
	$app = '_done';
}
