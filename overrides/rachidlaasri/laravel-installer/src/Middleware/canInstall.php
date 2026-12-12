<?php

namespace RachidLaasri\LaravelInstaller\Middleware;

use Closure;
use DB;
use Redirect;

class canInstall
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     * @param Redirector               $redirect
     *
     * @return mixed
     * @return \Illuminate\Http\RedirectResponse
     */
    public function handle($request, Closure $next)
    {
        if ($this->alreadyInstalled()) {
            $installedRedirect = config('installer.installedAlreadyAction');

            switch ($installedRedirect) {

                case 'route':
                    $routeName = config('installer.installed.redirectOptions.route.name');
                    $data = config('installer.installed.redirectOptions.route.message');

                    return redirect()->route($routeName)->with(['data' => $data]);
                    break;

                case 'abort':
                    abort(config('installer.installed.redirectOptions.abort.type'));
                    break;

                case 'dump':
                    $dump = config('installer.installed.redirectOptions.dump.data');
                    dd($dump);
                    break;

                case '404':
                case 'default':
                default:
                    abort(404);
                    break;
            }
        }

        return $next($request);
    }

    /**
     * If application is already installed.
     *
     * @return bool
     */
    public function alreadyInstalled()
    {
        // If file exists, the app is 100% installed
        if (file_exists(storage_path('.installed'))) {
            return true;
        }

        // If there is no file, make extra checks
        // If config is cached env() will always return empty
        // Use the configured default connection (mysql, pgsql, etc.), not only mysql.
        $db_default = config('database.default');
        $db_config = $db_default ? config('database.connections.'.$db_default) : null;

        if (config('app.url') && config('app.key')
            && $db_default && is_array($db_config)
            && !empty($db_config['host']) && !empty($db_config['port'])
            && !empty($db_config['database']) && !empty($db_config['username']) /*&& !empty($db_config['password'])*/
        ) {
            // Check DB connection
            try {
                \DB::connection()->getPdo();
            } catch (\Exception $e) {
                // Fail closed: if the installed state can not be verified (DB error),
                // treat the app as installed and do not expose the installer.
                return true;
            }

            // Allow to access the last installation page
            if (\Route::current()->getName()== 'LaravelInstaller::database' || \Route::current()->getName() == 'LaravelInstaller::final') {
                return false;
            }

            return true;
        } else {
            return false;
        }
        //return file_exists(storage_path('installed'));
    }
}
