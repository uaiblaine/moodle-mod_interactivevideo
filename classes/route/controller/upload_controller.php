<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_interactivevideo\route\controller;

use core\param;
use core\router\require_login;
use core\router\route;
use core\router\schema\parameters\path_parameter;
use core\router\schema\parameters\query_parameter;
use mod_interactivevideo\local\video\chunk_refused;
use mod_interactivevideo\local\video\upload_session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The chunk endpoint of the resumable video upload (docs/video-upload-pipeline.md, 4.2).
 *
 * A route of the 5.3 router, in the page group: /mod_interactivevideo/upload/{uploadid}/chunk, or with /r.php
 * in front on a site without $CFG->routerconfigured; the browser takes the URL from start_upload, which
 * builds it with \core\router\util::get_path_for_callable(). It is not a web service because the body is
 * the chunk's bytes, and it answers with real HTTP statuses and a small JSON body, which the browser's retry
 * logic reads ({@see chunk_refused}); ajax.php would answer every error with a 200.
 *
 * What the router does not do for it, and the route does: login is declared (without it an anonymous
 * request reaches the method even under forcelogin), with no automatic guest login; the session key is
 * checked explicitly; POST is listed. Every query parameter is declared, because the router drops the
 * undeclared ones from the request, the session key included, and as raw text, because a typed parameter
 * that fails its type answers a 500 in the page group: the method checks the values and answers 400.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upload_controller {
    /**
     * Write one chunk of an upload session: the request body, at the byte range of the query.
     *
     * @param ServerRequestInterface $request The request; the body is the chunk.
     * @param ResponseInterface $response The response to fill.
     * @param int $uploadid The session id, from the path.
     * @return ResponseInterface JSON: state, receivedbytes, filesize, leaseexpires; or error and its details.
     */
    #[route(
        path: '/upload/{uploadid:[0-9]+}/chunk',
        method: ['POST'],
        pathtypes: [
            new path_parameter(name: 'uploadid', type: param::INT),
        ],
        queryparams: [
            new query_parameter(name: 'start', type: param::RAW),
            new query_parameter(name: 'end', type: param::RAW),
            new query_parameter(name: 'sha256', type: param::RAW),
            new query_parameter(name: 'lease', type: param::RAW),
            new query_parameter(name: 'sesskey', type: param::RAW),
        ],
        requirelogin: new require_login(
            requirelogin: true,
            autologinguest: false,
        ),
    )]
    public function write_chunk(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $uploadid,
    ): ResponseInterface {
        try {
            // One guest account stands for every guest, so nothing it uploads could be told apart.
            if (!isloggedin() || isguestuser()) {
                throw new chunk_refused(403, 'guest');
            }
            if (!\core\router\util::confirm_sesskey($request)) {
                throw new chunk_refused(403, 'sesskey');
            }
            // Nothing below writes the PHP session, and a 16 MB chunk must not hold the user's other tabs.
            \core\session\manager::write_close();

            $answer = upload_session::write_chunk((int) $uploadid, $request->getQueryParams(), $request->getBody());
            return $this->json($response, 200, $answer);
        } catch (chunk_refused $refused) {
            return $this->json($response, $refused->status, $refused->to_array());
        }
    }

    /**
     * Answer with a JSON body.
     *
     * @param ResponseInterface $response The response.
     * @param int $status The HTTP status.
     * @param array $body The values.
     * @return ResponseInterface
     */
    private function json(ResponseInterface $response, int $status, array $body): ResponseInterface {
        $response->getBody()->write(json_encode($body));
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }
}
