<?php
namespace Stanford\SurveyUITweaks;

include_once ("emLoggerTrait.php");

use \REDCap;
use \Survey;

/**
 *
 * A bunch of little CSS and JS tweaks that help enhance survey functionality
 * TODO: Make configuration available from the actual Survey Settings page
 *
 * Class SurveyUITweaks
 * @package Stanford\SurveyUITweaks
 */
class SurveyUITweaks extends \ExternalModules\AbstractExternalModule
{
    use emLoggerTrait;

    public $settings;   // Per survey subsettings
    public $title;

    public $record;

    public $context;    // Args from calling hook function

    /**
     * Lazy-load the per-survey sub_settings.  Every hook calls this first.
     *
     * Deliberately NOT done in a constructor: the framework instantiates the module class
     * whenever module links are rendered, so constructor work runs on pages that never need
     * it, and getProjectId()/getSubSettings() are unreliable outside project context (crons,
     * non-project pages).  See https://github.com/vanderbilt/redcap-external-modules/issues/329
     * for why getSubSettings() in particular cannot be called that early.
     */
    function loadInstances() {
        if ($this->getProjectId() && empty($this->settings)) {
            // Load the project settings
            try {
                $this->settings = $this->getSubSettings('survey_tweaks');
            } catch (\Exception $e) {
                $this->emError("Exception:", $e->getTraceAsString());
                $this->settings = [];
            }
        }
        // $this->emDebug($this->settings);
    }

    ## THESE ARE TWEAKS FOR SURVEY BEFORE RENDER
    function redcap_every_page_before_render()
    {
        // Only call if on a survey page
        if (PAGE != 'surveys/index.php') return;

        if (empty($_GET['s']) || !is_string($_GET['s'])) return;
        $hash = preg_replace("/[^a-zA-Z0-9]+/", "", $_GET['s']);
        if ($hash === '') return;

        $project_id = $this->getProjectId();
        if (!empty($project_id)) {
            $q = $this->query('select rs.form_name from redcap_surveys rs
                join redcap_surveys_participants rsp on rs.survey_id = rsp.survey_id
                where rsp.hash = ? and rs.project_id = ?', [$hash, $project_id]);
        } else {
            $q = $this->query('select rs.form_name from redcap_surveys rs
                join redcap_surveys_participants rsp on rs.survey_id = rsp.survey_id
                where rsp.hash = ?', [$hash]);
        }

        $row = $q->fetch_assoc();
        if (empty($row['form_name'])) return;
        $instrument = $row['form_name'];

        // Only on an actual survey
        //if (empty($instrument)) return;

        $this->loadInstances();

        // Check if survey_login_on_save is enabled - if so, bypass survey login for first submission
        $this->bypassSurveyLoginForFirstSubmission($instrument, $hash);

        $survey_render_tweaks = array(
            'rename_next_button'            => 'renameNextButton2',
            'rename_previous_button'        => 'renamePreviousButton2'
        );

        foreach($survey_render_tweaks as $key=>$func) {
            $this->checkFeature($key, $func, $instrument);
        }
    }

    ## THESE ARE TWEAKS FOR SURVEY_PAGE_TOP
    function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance)
    {
        $this->loadInstances();
        $this->title = $instrument;

        $survey_page_top_tweaks = array(
            'remove_excess_td'              => 'removeExcessTd',
            'autoscroll'                    => 'autoscroll',
            'hide_queue_corner'             => 'hideQueueCorner',
            'hide_font_resize'              => 'hideFontResize',
            'hide_submit_button'            => 'hideSubmitButton',
            'rename_submit_button'          => 'renameSubmitButton',
            'hide_reset_button'             => 'hideResetButton',
            'rename_next_button'            => 'renameNextButton',
            'rename_previous_button'        => 'renamePreviousButton',
            'hide_required_text'            => 'hideRequiredText',
            'resize_survey'                 => 'resizeSurvey',
            'social_share'                  => 'socialShare',
            'responsive_td_fix'             => 'customTDFix'
        );

        foreach($survey_page_top_tweaks as $key=>$func) {
            $this->checkFeature($key, $func, $instrument);
        }

        $this->checkSurveyDuration($instrument);
        $this->checkMatrixRank($instrument);
        // TODO put recommendation to fix this as part of REDCap pull request.  for now put it in here
        echo "<style>#survey_logo { width:100% !important; height:auto !important; }</style>";
    }

    # TWEAKS FOR EVERY_PAGE_TOP
    function redcap_every_page_top($project_id)
    {
        $this->loadInstances();

        $every_page_top_tweaks = array();

        // Handle save and return page which doesn't fit under survey_page_top or survey_complete
        if (PAGE === "surveys/index.php" && isset($_GET['__return'])) {
            $every_page_top_tweaks['save_and_return_without_email'] = 'saveAndReturnWithoutEmail';
        }

        foreach($every_page_top_tweaks as $key=>$func) {
            // We do not have an instrument name in this hook so only global hooks are supported
            $this->checkFeature($key, $func, null);
        }
    }


    ## THESE ARE TWEAKS FOR SURVEY_COMPLETE
    function redcap_survey_complete($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance)
    {
        $this->loadInstances();

        $this->title = $instrument;
        $this->record = $record;

        $survey_complete_tweaks = array(
            'hide_queue_end'        => 'hideQueueEnd',
            'social_share'          => 'SocialShare',
            'survey_login_on_save'  => 'surveyLoginOnSave'
        );

        foreach($survey_complete_tweaks as $key=>$func) {
            $this->checkFeature($key, $func, $instrument);
        }
    }



    ## ACTUAL TWEAK FUNCTIONS - ADD MORE TO YOUR HEART'S CONTENT!

    /**
     * Detect whether the current request is served over HTTPS (including reverse proxies).
     * @return bool
     */
    private function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $proto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
            if ($proto === 'https') {
                return true;
            }
        }
        if (defined('APP_PATH_WEBROOT_FULL') && stripos(APP_PATH_WEBROOT_FULL, 'https://') === 0) {
            return true;
        }
        return false;
    }

    /**
     * Set a REDCap survey login cookie with Secure (on HTTPS), HttpOnly, and SameSite=Lax.
     * @param string $name
     * @param string $value
     * @param int $expires
     * @return void
     */
    private function setSurveyLoginCookie(string $name, string $value, int $expires): void
    {
        $secure = $this->isHttpsRequest();
        if (PHP_VERSION_ID >= 70300) {
            setcookie($name, $value, [
                'expires'  => $expires,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            setcookie($name, $value, $expires, '/; samesite=Lax', '', $secure, true);
        }
    }

    /**
     * This will do a login when the specified survey is saved.
     */
    function surveyLoginOnSave() {

        $project_id = $this->getProjectId();
        global $password_algo, $salt;
        $record = $this->record;

        // Skip if surveyLogin is not enabled or required cookie context is incomplete
        if (! Survey::surveyLoginEnabled()) return;
        if (empty($project_id) || $record === null || (string)$record === '' || empty($password_algo) || empty($salt)) return;

        // Add cookie to preserve the respondent's login "session" across multiple surveys in a project
        // Use salt2 from GLOBALS as REDCap does in the survey login code (surveys/index.php line ~1381)
        $salt2 = $GLOBALS['salt2'] ?? '';
        $hash_value = hash($password_algo, "$project_id|$record|$salt|$salt2");
        $this->setSurveyLoginCookie(
            'survey_login_pid' . $project_id,
            $hash_value,
            time() + (Survey::getSurveyLoginAutoLogoutTimer() * 60)
        );
        // Add second cookie that expires when the browser is closed (BOTH cookies must exist to auto-login respondent)
        $this->setSurveyLoginCookie('survey_login_session_pid' . $project_id, $hash_value, 0);

    }

    /**
     * Bypass survey login for first-time submissions when survey_login_on_save is enabled.
     *
     * Note: REDCap's Survey Login cookies (survey_login_pid* / survey_login_session_pid*) are
     * inherently project-wide (keyed by project_id|record|salt|salt2). To prevent minting
     * project-wide cookies for already-submitted records, Save & Return drafts, repeat
     * instances, or mismatched hashes, this method fails closed unless ALL checks pass:
     * - GET request and not a return-code flow (?__return)
     * - hash belongs to this project and instrument and is a participant (non-public) link
     * - no response row for this participant_id has first_submit_time, completion_time, or return_code
     * - exactly one non-empty record is associated with this participant_id
     * - that record has NO submitted or completed survey response anywhere in this project
     *
     * @param string $instrument The form/instrument name
     * @param string $hash The survey hash
     */
    function bypassSurveyLoginForFirstSubmission($instrument, $hash) {
        $project_id = $this->getProjectId();

        // Fail closed on missing context, non-GET requests, or Save & Return flows
        if (empty($project_id) || empty($instrument) || empty($hash)) return;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        if (isset($_GET['__return'])) return;

        // Skip if survey login is not enabled at project level
        if (! Survey::surveyLoginEnabled()) return;

        // Check if survey_login_on_save is enabled for this instrument
        $surveyLoginOnSaveEnabled = false;
        foreach ($this->settings as $settings) {
            if ($settings['survey_name'] == $instrument && !empty($settings['survey_login_on_save'])) {
                $surveyLoginOnSaveEnabled = true;
                break;
            }
        }

        if (!$surveyLoginOnSaveEnabled) return;

        // Verify the hash belongs to this project and instrument and retrieve participant info
        $q = $this->query('select rsp.participant_id, rsp.participant_email
            from redcap_surveys_participants rsp
            join redcap_surveys rs on rs.survey_id = rsp.survey_id
            where rsp.hash = ? and rs.project_id = ? and rs.form_name = ?', [$hash, $project_id, $instrument]);
        $row = $q->fetch_assoc();

        if (empty($row['participant_id'])) return;
        $participant_id = $row['participant_id'];

        // Skip for public surveys (participant_email is null/empty for public survey links)
        if (empty($row['participant_email'])) return;

        // Inspect ALL response rows for this participant_id (avoid LIMIT 1 bypassing a submitted row)
        $q2 = $this->query('select rsr.response_id, rsr.first_submit_time, rsr.completion_time, rsr.return_code, rsr.record
            from redcap_surveys_response rsr
            where rsr.participant_id = ?', [$participant_id]);

        $records = [];
        while ($respRow = $q2->fetch_assoc()) {
            // Fail closed if any response has been submitted, completed, or saved with a return code
            if (!empty($respRow['first_submit_time']) || !empty($respRow['completion_time']) || !empty($respRow['return_code'])) {
                return;
            }
            if (isset($respRow['record']) && (string)$respRow['record'] !== '') {
                $records[(string)$respRow['record']] = true;
            }
        }

        // Only proceed when associated with exactly one concrete record
        if (count($records) !== 1) return;
        reset($records);
        $record = (string)key($records);

        // Fail closed if this record already has ANY submitted/completed survey response in the project
        $q3 = $this->query('select 1
            from redcap_surveys_response rsr
            join redcap_surveys_participants rsp on rsp.participant_id = rsr.participant_id
            join redcap_surveys rs on rs.survey_id = rsp.survey_id
            where rs.project_id = ? and rsr.record = ?
              and (rsr.first_submit_time is not null or rsr.completion_time is not null)
            limit 1', [$project_id, $record]);
        if ($q3->fetch_assoc()) {
            return;
        }

        global $password_algo, $salt;
        if (empty($password_algo) || empty($salt)) return;

        // Check if cookies already exist (user might be refreshing page)
        $cookie_name = 'survey_login_pid' . $project_id;
        $session_cookie_name = 'survey_login_session_pid' . $project_id;

        // Only set cookies if they don't already exist
        if (!isset($_COOKIE[$cookie_name]) || !isset($_COOKIE[$session_cookie_name])) {
            $this->emDebug("Bypassing survey login for first submission on instrument: $instrument, record: $record");

            // Set cookies to bypass survey login
            // Use salt2 from GLOBALS as REDCap does in the survey login code
            $salt2 = $GLOBALS['salt2'] ?? '';
            $hash_value = hash($password_algo, "$project_id|$record|$salt|$salt2");

            $this->setSurveyLoginCookie(
                $cookie_name,
                $hash_value,
                time() + (Survey::getSurveyLoginAutoLogoutTimer() * 60)
            );
            $this->setSurveyLoginCookie($session_cookie_name, $hash_value, 0);

            // Also set in $_COOKIE so it's available immediately without page refresh
            $_COOKIE[$cookie_name] = $hash_value;
            $_COOKIE[$session_cookie_name] = $hash_value;
        }
    }

    function checkSurveyDuration($instrument) {
        // Array of arrays of duration_field => field_name
        $duration_fields = array();
        $duration_field_settings = $this->getSubSettings('survey_duration_fields');
        foreach ($duration_field_settings as $setting) {
            $duration_fields[] = $setting['duration_field'];
        }

        $metadata = REDCap::getDataDictionary('array',false,null,$instrument,false);
        foreach ($metadata as $field_name=>$field_attributes) {
            if (!in_array($field_name, $duration_fields) && preg_match('/@SURVEY-?DURATION(?=\s|$)/', $field_attributes['field_annotation'])) {
                $duration_fields[] = $field_name;
            }
        }

        // Dont do anything if we don't have any duration fields specified
        if (empty($duration_fields)) return false;

        // Filter duration fields by instrument
        $instrument_fields = REDCap::getFieldNames($instrument);
        $fields = array_intersect($duration_fields, $instrument_fields);

        // None of the fields are on the current form
        if (empty($fields)) return false;

        ?>
            <script>
                var SurveyDuration = SurveyDuration || {};
                SurveyDuration.fields = <?php echo json_encode($fields) ?>;
                <?php echo file_get_contents($this->getModulePath() . "js/surveyduration.js"); ?>
            </script>
        <?php
    }

    ## ACTUAL TWEAK FUNCTIONS - ADD MORE TO YOUR HEART'S CONTENT!
    function checkMatrixRank($instrument) {
        // Array of arrays of matrix_groups => field_name
        $matrix_groups  = array();
        $matrix_options = array();
        $field_settings = $this->getSubSettings('sortrank');

        foreach ($field_settings as $setting) {
            $matrix_groups[]                            = $setting['matrix_name'];
            $matrix_options[$setting['matrix_name']]    = array(
                 'show_rank_label'      => $setting['show_rank_label']
                ,'matrix_instructions'  => $setting['matrix_instructions']
                ,'randomize_options'    => $setting['randomize_options']
            );
        }

        // Dont do anything if we don't have any matrix_groups specified
        if (empty($matrix_groups)) return false;

        // Get Instrument Data Dictionary
        $instrument_dict_json =  REDCap::getDataDictionary($this->getProjectId(), "json", False, Null, array($instrument));
        $instrument_dict =  json_decode($instrument_dict_json,true);

        // IF Survey in Progress Will need to Get State... Scrape from existing?
        // Or Download here and redo... seems wasteful to do a duplicate

        $error_arr  = array();
        $matrix_arr = array();
        foreach($instrument_dict as $field){
            $mtx_grp = $field["matrix_group_name"];

            if(!empty($mtx_grp) && in_array($mtx_grp, $matrix_groups)){
                //Iterate through data dict. And look for Desired Matrix Ranks
                if(!array_key_exists($mtx_grp, $error_arr)) $error_arr[$mtx_grp] = array();

                //Verify field type = radio
                //Verify matrix_ranking = y
                if(empty($error_arr[$mtx_grp])) {
                    if ($field["field_type"] !== "radio") {
                        $error_arr[$mtx_grp][] = "field_type must be 'radio'";
                    }
                    if ($field["matrix_ranking"] !== "y") {
                        $error_arr[$mtx_grp][] = "matrix_ranking must be 'y'";
                    }
                }

                if(empty($error_arr[$mtx_grp])){
                    if(!array_key_exists($mtx_grp, $matrix_arr)) $matrix_arr[$mtx_grp] = array();
                    $matrix_arr[$mtx_grp][] = $field;
                }
            }
        }
        //LOG ANY ERRORS
        if(!empty($error_arr)){
            foreach($error_arr as $err_mtx_grp => $errs){
                if(!empty($errs)){
                    REDCap::logEvent("[". $this->PREFIX . "] Invalid Rank Matrix Config", "$err_mtx_grp : " . implode(", ", $errs));
                }
            }
        }

        // None of the matrix_groups are on the current form
        if (empty($matrix_arr)) return false;

        $rank_matrices = array();
        foreach($matrix_arr as $mtx_grp => $fields){
            $rank_matrices[$mtx_grp] = array();

            $field_names    = array();
            $field_labels   = array();
            foreach($fields as $field){
                $field_names[]  = $field["field_name"];
                $field_labels[] = $field["field_label"];
            }

            $choice_split = explode(" | ", $fields[0]["select_choices_or_calculations"]);
            $choice_arr = array();
            foreach($choice_split as $split){
                list($k,$v) = explode(",",$split, 2);
                $choice_arr[trim($k)] = trim($v);
            }

            $rank_matrices[$mtx_grp]["choices"] = $choice_arr;
            $rank_matrices[$mtx_grp]["header"]  = $fields[0]["section_header"];
            $rank_matrices[$mtx_grp]["names"]   = $field_names;
            $rank_matrices[$mtx_grp]["labels"]  = $field_labels;
            $rank_matrices[$mtx_grp]["options"] = $matrix_options[$mtx_grp];
        }


//        $this->emDebug($rank_matrices);

        ?>
        <style>
            .sort_rank_container {
                padding:2vh;
                overflow:hidden;
            }
            .draggable{
                display:inline-block;
                float:left;
                border:1px solid #efefef;
                border-radius:5px;
                padding:.25%;
                width:48%;
            }
            .draggable:last-child{
                margin-left:2%;
            }
            .draggable ul{
                margin:0;
                padding:0;
                list-style:none;
                position:relative;
                z-index:1;
            }
            .draggable li{
                display: block;
                border: 1px solid #ccc;
                margin: 1vh;
                padding: 2vh;
                border-radius: 5px;
                cursor: pointer;
                min-height: 2vh;
                background:#fff;
            }
            .draggable li:hover{
                background:#efefef;
            }
            .draggable p.alert{
                border:1px dashed #ccc !important;
                margin:20px;
                position:absolute;
                z-index:0;
            }
            .draggable li.branch_hidden{
                display:none;
                border:1px solid red;
            }
            .show_overide {
                display:table-row !important;
            }
        </style>
        <script>
            var MatrixRanking       = MatrixRanking || {};
            MatrixRanking.config    = <?php echo json_encode($rank_matrices) ?>;
            <?php
                //THE ORDER OF THE FOLLOWING 3 JS files MUST BE LIKE SO.
            echo file_get_contents($this->getModulePath() . "js/sortable.min.js");
                echo file_get_contents($this->getModulePath() . "js/jquery-sortable.js");
            echo file_get_contents($this->getModulePath() . "js/matrixranking.js");
            ?>
        </script>
        <?php
    }

    function removeExcessTd()
    {
        //remove the excess TD on left if $question_auto_numbering on
        global $question_auto_numbering;
        if ($question_auto_numbering == 0) {
            ?>
            <style>
                td.questionnum, td.questionnummatrix {
                    display: none !important;
                }

                /* When we clean up the left space, we can extend enhanced choice options
                to be full width for a better appearance */
                div.enhancedchoice label { width: 100% }

            </style>
            <?php
        }
    }

    function hideSubmitButton()
    {
        // TODO: Change to CSS fix instead of JS
        ?>
            <style>
                tr.surveysubmit {
                    opacity: 0;
                }
            </style>
            <script type="text/javascript">
                $(document).ready(function () {
                    $("button:contains('Submit')").hide();
                    $("tr.surveysubmit").css({"opacity":1});
                });
            </script>
        <?php
    }

    function hideQueueCorner()
    {
        ?>
        <style>
            #return_corner, #survey_queue_corner {
            display: none !important;
                    }
        </style>
        <?php
    }

    function hideFontResize()
    {
        ?>
        <style>
            #changeFont .nowrap {
                display: none;
            }
        </style>
        <?php
    }

    function autoscroll()
    {
        ?>
        <style>
            #autoscroll         { background-color: #666; display:inline-block; color: #fff !important; }
            #autoscroll.enabled { background-color: #8C1515; }
        </style>
        <?php
        echo "<script>" . file_get_contents($this->getModulePath() . "/js/autoscroll.js") . "</script>";
    }

    function socialShare(){
        // WHEN WE UPDATE TO FONTAWESOME 5, THEN CAN STOP USING THE HARD IMAGES, AND JUST USE THE FONT CALL
        ?>
        <style>
            #media_share { text-align:right; padding:5px 10px 10px; }
            #media_share .fa {
                font-size:18px;
                vertical-align: baseline;
                margin-left:3px;
                width:19px; height:19px;
            }
            #media_share .fa-facebook{
                background:url(<?php echo $this->getUrl('img/icon_social_media.png',true,true ) ?>) top left no-repeat;
                background-size:300%;
            }
            #media_share .fa-twitter{
                background:url(<?php echo $this->getUrl('img/icon_social_media.png',true,true ) ?>) top right no-repeat;
                background-size:300%;
            }
            #media_share .fa-linkedin{
                background:url(<?php echo $this->getUrl('img/icon_social_media.png',true,true ) ?>) -19px 0 no-repeat;
                background-size:300%;
            }
            #media_share .fa-facebook:before,
            #media_share .fa-linkedin:before,
            #media_share .fa-twitter:before{
                visibility:hidden;
            }
        </style>
        <?php
        $show_social_share_title    = $this->getProjectSetting("global_social_share_title");
        $pretty_title               = ucwords(str_replace("_", " ", $this->title));  //TODO theres a redcap function or var for this already somwher
        $survey_url                 = $this->getPublicSurveyUrl();

        $html   = "<div id='media_share'>";
        $html   .= "<span>Share :</span>";

        // TODO, BETTER WAY TO CURATE THIS FONTAWESOME LIST?
        $social_shares = array("envelope", "facebook", "twitter", "linkedin");
        foreach($social_shares as $key => $icon){
            $project_title  = !empty($show_social_share_title) ? $show_social_share_title . " " . $pretty_title : $pretty_title;
            switch($icon){
                case "envelope":
                    $href   = "mailto:?Subject=" . $project_title . "&amp;Body=" . $survey_url;
                    break;

                case "facebook":
                    $href   = "http://www.facebook.com/sharer.php?s=100&p%5burl%5d=" . $survey_url;
                    break;

                case "twitter":
                    $href   = "https://twitter.com/share?url=" . $survey_url;
                    break;

                case "linkedin":
                    $href   = "http://www.linkedin.com/shareArticle?mini=true&url=".$survey_url."&title=" . $project_title;
                    break;

                default :
                    $href   = "#"; //TODO ??
                    break;
            }

            $media  = $icon == "envelope" ? "email" : $icon;
            $title  = "Share via $media";
            $html .= "<a title='$title' href='$href'><i class='fa fa-$icon'></i></a>";
        }
        $html .= "</div>";
        ?>
        <script>
        $(document).ready(function(){
            var insertHTML = $("<?php echo $html ?>");
            insertHTML.insertBefore($("#pagecontent"));
        });
        </script>
        <?php
    }

    function customTDFix(){
        ?>
        <style>
            @media only screen and (max-width: 600px) {
                #survey_logo {
                    width:100% !important;
                    height:auto !important;
                }
                #questiontable td {
                    width:100%;
                    display:block !important;
                    box-sizing:border-box;
                    clear:both ;
                    max-width:initial !important;
                    flex: auto !important;
                }
            }
        </style>
        <script>
            $("#pagecontainer").attr("style","max-width:100% !important;");
        </script>
        <?php
    }


    function renameSubmitButton($name)
    {
        global $lang;
        ?>
        <style>
            tr.surveysubmit {
                opacity: 0;

            }
        </style>
        <script type="text/javascript">
            $(document).ready(function () {
                var newval = "<?php echo $name ?>";
                $("button:contains(<?php echo $lang['survey_200']; ?>)").text(newval);
                $("tr.surveysubmit").css({"opacity": 1});

                if($("button:contains(newval)")){
                    $('[name = "submit-btn-saverecord"]').attr('style', 'min-width: 140px; color: #800000; width: 100%; padding-left: 10px !important; padding-right: 10px !important; white-space: initial !important; overflow-wrap: break-word !important');
                }
            });
        </script>
        <?php
    }

    // For versions above 12.0.0 this function is called from the every_page_before_render hook
    function renameNextButton2($name) {
        // Skip if less than 12.0.0
        if (REDCap::versionCompare(REDCAP_VERSION, '12.0.0') < 0) return;

        global $lang;
        $lang['data_entry_536'] = $name;
    }

    // For versions less than 12.0.0 this function is called from the survey_page_top hook
    function renameNextButton($name)
    {
        // Skip if greater than 12.0.0
        if (REDCap::versionCompare(REDCAP_VERSION, '12.0.0') >= 0) return;
        global $lang;

        ?>
        <style>
            tr.surveysubmit{
                opacity: 0;
            }
        </style>
        <script type = "text/javascript">
            $(document).ready(function () {
                var newval = "<?php echo $name ?>";
                $("button:contains(<?php echo $lang['data_entry_213']; ?>)").text(newval);
                $("tr.surveysubmit").css({"opacity": 1});

                if($("button:contains(newval)")) {
                    $('[name = "submit-btn-saverecord"]').attr('style', 'min-width: 140px; color: #800000; width: 100%; padding-left: 10px !important; padding-right: 10px !important; white-space: initial !important; overflow-wrap: break-word !important');
                }
            });
        </script>
        <?php

    }

    //For versions above 12.0.0
    function renamePreviousButton2($name) {
        // Skip if less than 12.0.0
        if (REDCap::versionCompare(REDCAP_VERSION, '12.0.0') < 0) return;

        global $lang;
        $lang['data_entry_537'] = $name;
    }

    // For versions less than 12.0.0
    function renamePreviousButton($name)
    {
        // Skip if greater than 12.0.0
        if (REDCap::versionCompare(REDCAP_VERSION, '12.0.0') >= 0) return;

        global $lang;
        ?>
        <style>
            tr.surveysubmit{
                opacity: 0;
            }
        </style>
        <script type = "text/javascript">
            $(document).ready(function () {
                var newval = "<?php echo $name ?>";
                $("button:contains(<?php echo $lang['data_entry_214']; ?>)").text(newval);
                $("tr.surveysubmit").css({"opacity": 1});

                if($("button:contains(newval)")) {
                    $('[name = "submit-btn-saveprevpage"]').attr('style', 'min-width: 140px; color: #800000; width: 100%; padding-left: 10px !important; padding-right: 10px !important; white-space: initial !important; overflow-wrap: break-word !important');
                }
            });
        </script>
        <?php
    }

    // Hide the survey queue summary at the end of survey page
    function hideQueueEnd()
    {
        ?>
            <style>
                #survey_queue {
                    display: none !important;
                }
            </style>
        <?php
    }

    // Hide the reset links for radio questions
    function hideResetButton()
    {
        ?>
        <style>
            .smalllink { display:none !important; }
        </style>
        <script type="text/javascript">
            // $(document).ready(function () {
            //     $(".smalllink").remove();
            // });
        </script>
        <?php
    }

    function hideRequiredText()
    {
        ?>
        <script>
            $(document).ready(function() {
                $(".requiredlabel").text("*");
            });
        </script>
        <?php
    }

    function resizeSurvey($size)
    {
        ?>
        <script type = "text/javascript">
            $(document).ready(function(){
                $("#pagecontainer").attr('style', 'max-width: <?php echo $size?>% !important');
                $("#surveytitlelogo").attr('style', 'max-width: 95% !important');
            });
        </script>

        <?php
    }

    function saveAndReturnWithoutEmail()
    {
        ?>
        <style>
            #return_instructions {display:none;}
        </style>
        <script type = "text/javascript">
            $(document).ready(function(){
                $(document.querySelector("#return_instructions > div > div:nth-child(5)")).remove();
                $(document.querySelector("#return_instructions > div > div:nth-child(4) > span:nth-child(8)")).remove();
                $(document.querySelector("#return-step1")).text('A return code is *required* in order to continue the survey where you left off. Please write down the value listed below as well as as the URL of this page.');

                $('#provideEmail').html("<label>You may bookmark this page to return to the survey or copy this url:</label>" +
                    "<div><code>" + window.location.href + "</code></div>");
                setTimeout(function() {
                    $('#return_instructions').fadeIn();
                }, 550);
            });
        </script>
        <?php
}




    /**
     * A helper that assumes the keyNames for global or survey-specific are the same
     * @param       $keyName        // This is the name of the key for the survey-specific setting (should be checkbox)
     * @param       $funcName       // This is the function to call if true
     * @param       $instrument     // This is the current instrument
     * @param array $args           // This is an optional array of parameters to pass to the function
     *                              // otherwise the return value from the keyName setting is passed to the function
     */
    function checkFeature($keyName, $funcName, $instrument, $args = array())
    {
        $globalKey          = 'global_' . $keyName;
        $projectSettings    = $this->getProjectSettings();
        $keyFound           = array_key_exists($globalKey, $projectSettings);

        $global_setting     = $this->getProjectSetting($globalKey);

        //check for instrument level override
        $instrument_override = false;
        if (!empty($instrument)) {
            foreach ($this->settings as $settings) {
                if (array_key_exists($keyName, $settings)) $keyFound = true;
                if ($settings['survey_name'] == $instrument && $settings[$keyName]) {
                    $this->emDebug("enabling  $funcName on $instrument");
                    $instrument_override = true;
                    call_user_func_array(array($this, $funcName), empty($args) ? array($settings[$keyName]) : $args);
                }
            }
        }
        if ($global_setting and ! $instrument_override) {
            call_user_func_array(array($this, $funcName), empty($args) ? array($global_setting) : $args);
        }

        // if (!$keyFound) $this->emError("Unable to find key $keyName in settings");
    }

    // TODO: Build function to determine which are enabled
    function getEnabledTweaks() {
        foreach($this::SURVEY_PAGE_TOP_TWEAKS as $key=>$func) {
            if ($this->getProjectSetting('global_' . $key)) {
            }
        }
    }

}
