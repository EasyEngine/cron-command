<?php

use EE\Model\Cron;
use function EE\Site\Utils\auto_site_name;

/**
 * Manages cron on easyengine sites and host machine.
 *
 * @package ee-cli
 */
class Cron_Command extends EE_Command {

	/**
	 * ofelia runs host jobs (job-local) inside the scheduler container and has no user option for them.
	 */
	const HOST_USER_ERROR = '--user is not supported for host cron jobs: they run as root in the cron scheduler container.';

	/**
	 * Adds a cron job to run a command at specific interval etc.
	 *
	 * ## OPTIONS
	 *
	 * [<site-name>]
	 * : Name of site to run cron on.
	 *
	 * --command=<command>
	 * : Command to schedule.
	 *
	 * --schedule=<schedule>
	 * : Time to schedule. Format is same as Linux cron.
	 *
	 * [--user=<user>]
	 * : User to execute command as. Not supported for host cron jobs.
	 *
	 * We also have helper to easily specify scheduling format:
	 *
	 * | Entry                  | Description                                | Equivalent To
	 * | -----                  | -----------                                | -------------
	 * | @yearly (or @annually) | Run once a year, midnight, Jan. 1st        | 0 0 1 1 *
	 * | @monthly               | Run once a month, midnight, first of month | 0 0 1 * *
	 * | @weekly                | Run once a week, midnight between Sat/Sun  | 0 0 * * 0
	 * | @daily (or @midnight)  | Run once a day, midnight                   | 0 0 * * *
	 * | @hourly                | Run once an hour, beginning of hour        | 0 * * * *
	 *
	 * You may also schedule a job to execute at fixed intervals, starting at the time it's added or cron is run.
	 * This is supported by following format:
	 *
	 * - @every <duration>
	 *
	 * Where duration can be combination of:
	 *    <number>h  - hour
	 *    <number>m  - minute
	 *    <number>s  - second
	 *
	 *    So 1h10m2s is also a valid duration
	 *
	 * ## EXAMPLES
	 *
	 *     # Adds a cron job on example.com every 10 minutes
	 *     $ ee cron create example.com --command='wp cron event run --due-now' --schedule='@every 10m'
	 *
	 *     # Adds a cron job on example.com every 1 minutes
	 *     $ ee cron create example.com --command='wp cron event run --due-now' --schedule='* * * * *'
	 *
	 *     # Adds a cron job on example.com every 1 minutes run as user www-data
	 *     $ ee cron create example.com --command='wp cron event run --due-now' --schedule='* * * * *' --user=www-data
	 *
	 *     # Adds a cron job to host running EasyEngine
	 *     $ ee cron create host --command='wp cron event run --due-now' --schedule='@every 10m'
	 *
	 *     # Adds a cron job to host running EasyEngine
	 *     $ ee cron create host --command='wp media regenerate --yes' --schedule='@weekly'
	 */
	public function create( $args, $assoc_args ) {

		\EE\Service\Utils\init_global_container( GLOBAL_CRON );

		EE\Utils\delem_log( 'ee cron add start' );

		if ( ! isset( $args[0] ) || 'host' !== $args[0] ) {
			$args = auto_site_name( $args, 'cron', __FUNCTION__ );
		}

		$site     = EE\Utils\remove_trailing_slash( $args[0] );
		$command  = EE\Utils\get_flag_value( $assoc_args, 'command' );
		$schedule = EE\Utils\get_flag_value( $assoc_args, 'schedule' );
		$user     = EE\Utils\get_flag_value( $assoc_args, 'user' );

		if ( 'host' === $args[0] ) {
			if ( null !== $user ) {
				EE::error( self::HOST_USER_ERROR );
			}
		} else {
			$this->validate_site( $site );
			if ( $user === null ) {
				$user = 'www-data';
			}
			$this->validate_user( $user );
		}

		$schedule = $this->validate_schedule( $schedule );
		$command  = $this->prepare_command( $command );

		$cron_data = [
			'site_url' => $site,
			'command'  => $command,
			'schedule' => $schedule,
		];

		// A uid of 0 is a valid user, so test for presence, not truthiness.
		if ( null !== $user ) {
			$cron_data['user'] = $user;
		}

		$id = Cron::create( $cron_data );

		$this->update_config_or_undo(
			function () use ( $id ) {
				$cron     = new Cron();
				$cron->id = $id;
				$cron->delete();
			},
			'created'
		);

		EE::success( 'Cron created successfully' );
		EE\Utils\delem_log( 'ee cron add end' );
	}

	/**
	 * Ensures given command will not create problem with INI syntax.
	 * Semicolons and Hash(#) in commands do not work for now due to limitation of INI style config ofelia uses.
	 * See https://github.com/EasyEngine/cron-command/issues/4.
	 *
	 * @param string $command Command whose syntax needs to be validated.
	 *
	 * @throws \EE\ExitException
	 */
	private function validate_command( $command ) {

		if ( '' === trim( (string) $command ) ) {
			EE::error( 'The cron command cannot be empty.' );
		}
		if ( strpos( $command, ';' ) !== false ) {
			EE::error( 'Command chaining using `;` - semi-colon is not supported currently. You can either use `&&` or `||` or creating a second cron job for the chained command.' );
		}
		if ( strpos( $command, '#' ) !== false ) {
			EE::error( 'EasyEngine does not support commands with #' );
		}
		if ( ! EE\Cron\Utils\is_ini_safe( $command ) ) {
			EE::error( 'EasyEngine does not support commands with an unbalanced double quote, a backslash that does not escape a double quote, or invalid UTF-8.' );
		}
	}

	/**
	 * Validates a command and returns it as it is stored, wrapped in `sh -c`.
	 *
	 * @param string $command Command passed to the command.
	 *
	 * @throws \EE\ExitException
	 *
	 * @return string Command to store.
	 */
	private function prepare_command( $command ) {

		$this->validate_command( $command );
		$command = $this->add_sh_c_wrapper( $command );
		// A command passed already wrapped is stored as is, so its payload can still be empty.
		if ( self::has_empty_shell_payload( $command ) ) {
			EE::error( 'The cron command cannot be empty.' );
		}

		return $command;
	}

	/**
	 * Whether a command is `<shell> -c` whose command string, after shell quote removal, is blank.
	 *
	 * @param string $command Command as stored.
	 *
	 * @return bool
	 */
	private static function has_empty_shell_payload( $command ) {

		$words = self::shell_words( $command );
		if ( count( $words ) < 2 || '-c' !== $words[1] || ! in_array( basename( $words[0] ), [ 'sh', 'bash', 'dash', 'ash', 'zsh', 'ksh' ], true ) ) {
			return false;
		}

		return ! isset( $words[2] ) || '' === trim( $words[2] );
	}

	/**
	 * Splits a command into words the way sh does, up to the first unquoted operator (`;` is refused earlier).
	 * Adjacent quoted and unquoted parts join, so `-c''` is `-c` and `''''` is one empty word.
	 *
	 * @param string $command Command.
	 *
	 * @return string[]
	 */
	private static function shell_words( $command ) {

		$words = [];
		$word  = null;
		$quote = '';
		for ( $i = 0, $length = strlen( $command ); $i < $length; $i++ ) {
			$char = $command[ $i ];
			if ( '' === $quote && ( ctype_space( $char ) || false !== strpos( '<>|&()', $char ) ) ) {
				if ( null !== $word ) {
					$words[] = $word;
					$word    = null;
				}
				if ( ! ctype_space( $char ) ) {
					return $words;
				}
				continue;
			}
			$word = (string) $word;
			if ( '' === $quote && ( "'" === $char || '"' === $char ) ) {
				$quote = $char;
			} elseif ( '' !== $quote && $char === $quote ) {
				$quote = '';
			} elseif ( '\\' === $char && $i + 1 < $length && ( '' === $quote || ( '"' === $quote && false !== strpos( "$`\"\\\n", $command[ $i + 1 ] ) ) ) ) {
				// Inside double quotes a backslash only escapes $ ` " \ and a newline.
				$word .= $command[ ++$i ];
			} else {
				$word .= $char;
			}
		}
		if ( null !== $word ) {
			$words[] = $word;
		}

		return $words;
	}

	/**
	 * Ensures a schedule is valid for ofelia, which otherwise silently skips the job.
	 *
	 * @param string $schedule Schedule passed to the command.
	 *
	 * @throws \EE\ExitException
	 *
	 * @return string Schedule to store.
	 */
	private function validate_schedule( $schedule ) {

		$schedule = EE\Cron\Utils\validate_schedule( $schedule );
		if ( false === $schedule ) {
			EE::error( 'Schedule format should be same as Linux cron or schedule helper syntax(Check help for this)' );
		}

		return $schedule;
	}

	/**
	 * Ensures a site exists, is enabled and has a php container to run cron jobs in.
	 *
	 * @param string $site Site name.
	 *
	 * @throws \EE\ExitException
	 */
	private function validate_site( $site ) {

		$site_info = \EE\Site\Utils\get_site_info( [ $site ] );
		if ( ! EE_DOCKER::service_exists( 'php', $site_info['site_fs_path'] ) ) {
			EE::error( $site . ' does not have PHP container.' );
		}
	}

	/**
	 * Ensures a user is a docker exec user (name or uid, optionally with a group), which is safe in the scheduler config and in run-now's shell command.
	 *
	 * @param string $user User passed to the command.
	 *
	 * @throws \EE\ExitException
	 */
	private function validate_user( $user ) {

		if ( ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]*(:[A-Za-z0-9_][A-Za-z0-9_.-]*)?$/', $user ) ) {
			EE::error( 'Invalid user: ' . $user );
		}
	}

	/**
	 * Adds wrapper of `sh -c` to execute composite commands through docker exec properly.
	 *
	 * @param string $command Passed command.
	 *
	 * @return string Command with properly added wrapper.
	 */
	private function add_sh_c_wrapper( $command ) {
		if ( strpos( $command, 'sh -c' ) !== false ) {
			return $command;
		}

		return "sh -c '" . $command . "'";
	}

	/**
	 * Updates a cron job.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID of cron to update.
	 *
	 * [--site=<site>]
	 * : Command to schedule.
	 *
	 * [--command=<command>]
	 * : Command to schedule.
	 *
	 * [--schedule=<schedule>]
	 * : Time to schedule. Format is same as Linux cron.
	 *
	 * [--user=<user>]
	 * : User to execute command as. Not supported for host cron jobs.
	 *
	 * We also have helper to easily specify scheduling format:
	 *
	 * | Entry                   | Description                                | Equivalent To
	 * | -----                   | -----------                                | -------------
	 * | @yearly (or @annually)  | Run once a year, midnight, Jan. 1st        | 0 0 1 1 *
	 * | @monthly                | Run once a month, midnight, first of month | 0 0 1 * *
	 * | @weekly                 | Run once a week, midnight between Sat/Sun  | 0 0 * * 0
	 * | @daily (or @midnight)   | Run once a day, midnight                   | 0 0 * * *
	 * | @hourly                 | Run once an hour, beginning of hour        | 0 * * * *
	 *
	 * You may also schedule a job to execute at fixed intervals, starting at the time it's added or cron is run.
	 * This is supported by following format:
	 *
	 * - @every <duration>
	 *
	 * Where duration can be combination of:
	 *    <number>h  - hour
	 *    <number>m  - minute
	 *    <number>s  - second
	 *
	 *    So 1h10m2s is also a valid duration
	 *
	 * ## EXAMPLES
	 *
	 *     # Updates site to run cron on
	 *     $ ee cron update 1 --site='example1.com'
	 *
	 *     # Updates command of cron
	 *     $ ee cron update 1 --command='wp cron event run --due-now'
	 *
	 *     # Updates command and user of cron
	 *     $ ee cron update 1 --command='wp cron event run --due-now' --user=root
	 *
	 *     # Updates schedule of cron
	 *     $ ee cron update 1 --schedule='@every 1m'
	 */
	public function update( $args, $assoc_args ) {

		EE\Utils\delem_log( 'ee cron add start' );

		$data_to_update = [];
		$site           = EE\Utils\get_flag_value( $assoc_args, 'site' );
		$command        = EE\Utils\get_flag_value( $assoc_args, 'command' );
		$schedule       = EE\Utils\get_flag_value( $assoc_args, 'schedule' );
		$user           = EE\Utils\get_flag_value( $assoc_args, 'user' );
		$cron_id        = $args[0];

		if ( null !== $command ) {
			$command = $this->prepare_command( $command );
		}

		// Values like "0" are passed values, so test for presence, not truthiness.
		if ( null === $site && null === $command && null === $schedule && null === $user ) {
			EE::error( 'You should specify at least one of - site, command, schedule or user to update' );
		}

		$cron = Cron::find( $cron_id );
		if ( ! $cron ) {
			EE::error( 'Unable to find cron with id ' . $cron_id );
		}

		if ( null !== $site ) {
			$site = EE\Utils\remove_trailing_slash( $site );
			if ( 'host' !== $site ) {
				$this->validate_site( $site );
			}
			$data_to_update['site_url'] = $site;
		}

		// Validate everything before the user warning below, so it isn't printed for an update that then fails.
		if ( null !== $command ) {
			$data_to_update['command'] = $command;
		}
		if ( null !== $schedule ) {
			$data_to_update['schedule'] = $this->validate_schedule( $schedule );
		}

		// Same user rules as create, applied to the job as it will be after the update.
		if ( 'host' === ( null !== $site ? $site : $cron->site_url ) ) {
			if ( null !== $user ) {
				EE::error( self::HOST_USER_ERROR );
			}
			if ( '' !== (string) $cron->user ) {
				EE::warning( sprintf( 'Host cron jobs run as root in the cron scheduler container, dropping user %s.', $cron->user ) );
				$data_to_update['user'] = null;
			}
		} elseif ( null !== $user ) {
			$this->validate_user( $user );
			$data_to_update['user'] = $user;
		} elseif ( '' === (string) $cron->user ) {
			$data_to_update['user'] = 'www-data';
		}

		Cron::update( [ 'id' => $cron_id ], $data_to_update );

		$this->update_config_or_undo(
			function () use ( $cron ) {
				// $cron still holds the row as it was before the update.
				$cron->save();
			},
			'updated'
		);

		EE::success( 'Cron update Successfully' );

		EE\Utils\delem_log( 'ee cron add end' );
	}

	/**
	 * Lists scheduled cron jobs.
	 *
	 * ## OPTIONS
	 *
	 * [<site-name>]
	 * : Name of site whose cron will be displayed.
	 *
	 * [--all]
	 * : View all cron jobs.
	 *
	 * ## EXAMPLES
	 *
	 *     # Lists all scheduled cron jobs
	 *     $ ee cron list
	 *
	 *     # Lists all scheduled cron jobs of a site
	 *     $ ee cron list example.com
	 *
	 * @subcommand list
	 */
	public function _list( $args, $assoc_args ) {

		$all = EE\Utils\get_flag_value( $assoc_args, 'all' );

		if ( ( ! isset( $args[0] ) || 'host' !== $args[0] ) && ! $all ) {
			$args = auto_site_name( $args, 'cron', 'list' );
		}

		if ( isset( $args[0] ) ) {
			$crons = Cron::where( 'site_url', $args[0] );
		} else {
			$crons = Cron::all();
		}

		if ( empty( $crons ) ) {
			EE::error( 'No cron jobs found.' );
		}

		$fields = [ 'id', 'site_url', 'user', 'command', 'schedule' ];
		// Rows as arrays: the formatter reports a model's NULL column (a host job's user) as an invalid field.
		$rows = array_map( function ( $cron ) use ( $fields ) {
			$row = [];
			foreach ( $fields as $field ) {
				$row[ $field ] = (string) $cron->$field;
			}

			return $row;
		}, $crons );

		EE\Utils\format_items( 'table', $rows, $fields );
	}

	/**
	 * Runs a cron job
	 *
	 * ## OPTIONS
	 *
	 * <cron-id>
	 * : ID of cron to run.
	 *
	 * ## EXAMPLES
	 *
	 *     # Runs a cron job
	 *     $ ee cron run-now 1
	 *
	 * @subcommand run-now
	 */
	public function run_now( $args ) {

		$cron = Cron::find( $args[0] );

		if ( empty( $cron ) ) {
			EE::error( 'No such cron with id ' . $args[0] );
		}

		$command = $cron->command;

		// A host job has no site, so there is no php container to look up.
		if ( 'host' === $cron->site_url ) {
			EE::exec( $command, true, true );

			return;
		}

		$container = EE\Cron\Utils\site_php_container( $cron->site_url );
		$user      = '' === (string) $cron->user ? 'root' : $cron->user;

		EE::exec( "docker exec --user=$user $container $command", true, true );
	}

	/**
	 * Deletes a cron job
	 *
	 * ## OPTIONS
	 *
	 * <cron-id>
	 * : ID of cron to be deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     # Deletes a cron jobs
	 *     $ ee cron delete 1
	 *
	 */
	public function delete( $args ) {

		$id   = $args[0];
		$cron = Cron::find( $id );

		if ( ! $cron ) {
			EE::error( 'Unable to find cron with id ' . $id );
		}

		$cron->delete();

		$this->update_config_or_undo(
			function () use ( $cron ) {
				$row = [];
				foreach ( [ 'id', 'site_url', 'user', 'command', 'schedule' ] as $column ) {
					$row[ $column ] = $cron->$column;
				}
				Cron::create( $row );
			},
			'deleted'
		);

		EE::success( 'Deleted cron with id ' . $id );
	}

	/**
	 * Writes the scheduler config, or undoes the DB change and exits when it can't be written.
	 *
	 * @param callable $undo   Restores the cron table as it was before the change.
	 * @param string   $action What the command did, for the error message.
	 */
	private function update_config_or_undo( callable $undo, $action ) {

		if ( EE\Cron\Utils\update_cron_config() ) {
			return;
		}

		$message = "Cron not $action: the cron scheduler config could not be written.";
		try {
			$undo();
		} catch ( \Exception $e ) {
			$message .= ' Its DB change could not be undone either: ' . $e->getMessage();
		}
		EE::error( $message );
	}
}
