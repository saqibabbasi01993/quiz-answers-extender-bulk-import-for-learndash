=== Quiz Answers Extender & Bulk Import for LearnDash ===
Contributors: saqibabbasi
Tags: learndash, quiz, explanation, csv import, lms
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.43
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Explain every answer of LearnDash Single Choice questions, bulk import questions from CSV, and add conditional quiz chains.

== Description ==

Quiz Answers Extender & Bulk Import for LearnDash lets you explain *why* each answer of a quiz question is right or wrong, bulk import questions from CSV, and control how students move through quizzes and final exams.

**Features**

* Answer explanations for Single Choice questions, edited under each answer in the question editor or in the Quiz Builder, shown on the "View Questions" review and optionally right after "Check".
* Explanations load only after the quiz is completed, so they are never in the page source.
* Per-quiz control: follow the site defaults, LearnDash's default behavior, or the quiz's own choice.
* CSV importer for Single Choice questions, answers and explanations, with duplicate detection.
* Conditional quiz progression: lesson, topic and cross-lesson quiz chains with optional round limits.
* Exam versions: a random version per student, and a different one after a fail.
* Random final exam: two exam lessons with quizzes drawn at random from a pool, one attempt at Final Exam 1 and a different quiz at Final Exam 2.
* Carry-forward quizzes: correct answers are kept until the student reaches the required number.
* Editable messages and colors for every student notice, and a settings page with a switch for each feature.

How each feature works, with diagrams and setup steps, is explained in the FAQ.

**Requirements**

An add-on for [LearnDash LMS](https://www.learndash.com/), which must be installed and active. This is an independent plugin, not affiliated with, endorsed by, or sponsored by LearnDash. LearnDash is a trademark of its respective owner.

== Installation ==

1. Install and activate LearnDash LMS (required; activation is refused without it).
2. Upload the `quiz-answers-extender-bulk-import-for-learndash` folder to `/wp-content/plugins/`, or install the plugin from the Plugins > Add New screen.
3. Activate the plugin through the Plugins screen.
4. Edit any Single Choice question and fill in the "Answer Explanation" field under each answer, or open LearnDash LMS > Import Questions to import questions from a CSV file.

== Frequently Asked Questions ==

= Which question types are supported? =

Single Choice questions. Other question types are left untouched.

= When do students see the explanations? =

You choose in LearnDash LMS > Quiz Answers Extender:

* **At the end of the quiz** (on by default): on the results screen, after they click "View Questions". Logged-in students must have completed the quiz.
* **After each question** (off by default): right after they click "Check". The quiz needs LearnDash's "Display results after each submitted answer" option, which adds the Check button. Explanations of a question are only sent after LearnDash has graded the student's answer.

Both can be on at the same time; each explanation is shown once. The "Explanations to show" setting chooses between explanations for every answer option (default) or only for the option the student selected. Guests can see explanations for quizzes that are not part of a course, or that belong to an "open" course.

= What is the CSV format? =

The first row must contain these column headers:

`question_title, question_text, answer_1, answer_2, answer_3, answer_4, correct_answer, explanation_1, explanation_2, explanation_3, explanation_4`

* At least two answers are required; empty answer columns are skipped.
* `correct_answer` is the number (1-4) of the correct answer column.
* `question_title` or `question_text` is required (the other is filled in automatically).
* Comma or semicolon separated, UTF-8 encoded. Files saved by Excel as Windows-1252 are converted automatically.

A sample file can be downloaded from the importer page.

= Can different quizzes behave differently? =

Yes. The settings page holds the site defaults. On any quiz's edit screen, the "Answer explanations" box can keep "Use site default" or choose:

* Feedback: LearnDash default (no explanations), At the end of the quiz, After each question, or After each question and at the end.
* Explanations to show: Selected option only, or All answer options.

A quiz's own choice always wins. When feedback is off for a quiz, the plugin adds nothing to it and LearnDash grading, results and progress work exactly as normal.

= Which quiz chain type should I use? =

Conditional quiz progression turns a group of quizzes into a *quiz chain*. Instead of retaking the same quiz until they pass, students move through the chain: failing a quiz sends them to the next quiz (or topic, or lesson) to study and try again, and passing any quiz of the chain completes the whole group for them. Pass or fail always comes from LearnDash, using each quiz's own passing score.

There are three chain types, one for each way a course can be built. Pick the one that matches where your quizzes are placed. Each type has its own switch in LearnDash LMS > Quiz Answers Extender, and is then switched on per lesson in that lesson's edit screen. The settings page and each lesson box show a "How this chain works" guide with the same diagrams as below.

*1. Lesson quiz chain* (setting: "Use quiz chains in lessons"). Use it when the quizzes are placed directly in the lesson:

    Lesson
     ├─ Quiz 1
     └─ Quiz 2

*2. Topic quiz chain* (setting: "Enable Topic-Based Conditional Quiz Progression"). Use it when each topic of the lesson has its own quiz:

    Lesson
     ├─ Topic 1
     │   └─ Quiz 1
     └─ Topic 2
         └─ Quiz 2

*3. Cross-lesson quiz chain* (setting: "Enable Cross-Lesson Conditional Quiz Progression"). Use it when consecutive lessons each have a quiz (a lesson with no quiz in its topics can use a quiz placed directly in the lesson):

    Lesson 1
     └─ Topic 1
         └─ Quiz 1
    Lesson 2
     └─ Topic 2
         └─ Quiz 2

Each lesson uses one chain type only: a lesson with a lesson or topic quiz chain is never part of a cross-lesson chain.

*Messages.* The results screen messages and page notices of each chain type can be changed in the settings, each with its own colors.

= How do quiz chains work? =

There are three chain types: lesson quiz chains (quizzes placed directly in a lesson), topic quiz chains (each topic of a lesson has a quiz) and cross-lesson quiz chains (consecutive lessons that each have a quiz). The "How this chain works" guide under each switch in the settings, and in each lesson's chain box, shows the course structure each type is made for.

Turn on "Use quiz chains in lessons" in LearnDash LMS > Quiz Answers Extender, then open a lesson and switch on "Treat this lesson's quizzes as a chain" in its "Quiz chain" box. The chain is every quiz placed directly in the lesson, in course builder order (at least two).

Students move forward one quiz at a time. During a round only their current quiz can be opened: earlier and later quizzes are locked (opening them by link, URL or the browser's Back button sends the student to their current quiz), and the Restart button is hidden.

* Student passes their current quiz: every other quiz in the chain is completed for them, the lesson is completed, and the results screen moves on to the next lesson of the course after a 10-second countdown (clicking "View Questions" stops the countdown). LearnDash's own "Continue" button also goes to the next lesson. After the last lesson, students go where LearnDash sends them next (for example the course completion page).
* Student fails a quiz that is not the last: they continue to the next quiz. The failed quiz is NOT marked complete. Under Linear progression the student's current quiz is opened through LearnDash's documented `learndash_course_progression_enabled` filter, only for the request in which that student opens or submits that quiz; every other page keeps Linear progression.
* Student fails the last quiz: they are sent back to the lesson and a new round starts with the first quiz. This repeats until they pass.
* An attempt on a locked quiz (for example from a tab opened earlier) is recorded by LearnDash as usual but does not move the chain.
* After the chain is passed, the quizzes can be retaken normally (LearnDash only).

The lesson is completed once every quiz and topic in it is complete. If a lesson-level rule such as a forced lesson timer or video progression would still block it, the plugin marks it complete the way an administrator does in the student's profile. Lessons with an assignment still wait for it (approval) as usual, and lessons with unfinished topics send the student back to finish them.

Pass or fail always comes from LearnDash, using each quiz's passing score. Failed quizzes are never recorded as complete. Only when the chain is passed are the other quizzes completed (LearnDash completes a lesson only when all its quizzes are complete), the same way an administrator marks a quiz complete in a user's profile; real attempts, scores and statistics are never edited or deleted. Don't limit retakes on chain quizzes, don't set Quiz Prerequisites on them, and avoid essay questions (results awaiting grading are not acted on). Only logged-in students are affected.

Updating from 1.0.8: lessons that contained a quiz pair get their chain switched on automatically, using the course builder order of all their quizzes.

= How do topic quiz chains work? =

Turn on "Enable Topic-Based Conditional Quiz Progression" in LearnDash LMS > Quiz Answers Extender, then open a lesson and switch on "Treat this lesson's topic quizzes as a chain" in its "Topic quiz chain" box. The chain is every topic of the lesson that contains a quiz, in course builder order (at least two). Each topic's chain quiz is the first quiz placed in that topic. This feature has its own setting and works independently of lesson quiz chains.

* Student fails the quiz of a topic that is not the last: the results screen shows a button to the next topic. Nothing is marked complete.
* Student fails the quiz of the last topic: the button leads back to the first topic and a new round starts. This repeats until they pass.
* Student passes the quiz of their current topic: every topic of the lesson and every quiz inside those topics is completed for them and the lesson is completed. The results screen button and LearnDash's own "Continue" button lead to the next lesson.

The results screen does not move on by itself; students click the button. When passing, every topic of the lesson (including the topic of the quiz just passed) and the lesson are completed in one LearnDash progress update, as an administrator does in the student's profile. The student's next request (the results screen, "Continue" or any page of the lesson) checks that every topic and the lesson are complete and finishes anything missing.

During a round only the current topic's quiz can be opened; other topic quizzes in the chain redirect to the current topic. Topic pages are not locked. Under Linear progression the current topic and its quiz are opened through LearnDash's `learndash_course_progression_enabled` filter, only for the request in which that student opens or submits them.

Pass or fail always comes from LearnDash. The lesson is completed once every quiz and topic in it is complete, so quizzes placed directly in the lesson (outside topics) still have to be completed. Topics or lessons with an assignment wait for it as usual. Only logged-in students are affected. Don't limit retakes on chain quizzes, don't set Quiz Prerequisites on them, and avoid essay questions.

= How do cross-lesson quiz chains work? =

Turn on "Enable Cross-Lesson Conditional Quiz Progression" in LearnDash LMS > Quiz Answers Extender, then switch on "Include this lesson in a cross-lesson quiz chain" in the "Cross-lesson quiz chain" box of each lesson that should take part. Consecutive lessons with the switch on (course builder order) form one chain; at least two. Each lesson's chain quiz is the first quiz found in its topics or, when its topics have none, the first quiz placed directly in the lesson. The box shows the chain order.

* Student fails the quiz of a lesson that is not the last of the chain: the results screen (and LearnDash's "Continue" button) leads to the next lesson of the chain. Nothing is marked complete.
* Student fails the quiz of the last lesson: back to the first lesson, a new round starts. This repeats until they pass.
* Student passes the quiz of their current lesson: every quiz (in topics and placed directly in the lessons), every topic and every lesson of the chain is completed, and the button leads to the lesson after the chain. They are never sent back into the chain.

During a round only the current lesson's chain quiz can be opened; the other chain quizzes redirect to the current lesson. Lesson and topic pages of the chain are not locked, but everything after the chain (later lessons, their topics and quizzes, and quizzes placed directly in the course) redirects to the student's current chain lesson until they pass, whatever the course's progression setting. LearnDash administrators are not redirected; the `ldae_cross_progression_lock_following` filter can turn this lock off. Under Linear progression the current lesson, its topics and quizzes are opened only for the request in which that student opens or submits them.

Priority: a lesson that uses a lesson quiz chain or a topic quiz chain (with that feature turned on) is never part of a cross-lesson chain and ends the run, so each quiz is handled by one chain type only. The lesson box says when this applies. Topics or lessons with an assignment wait for it as usual. Only logged-in students are affected. Don't limit retakes on chain quizzes, don't set Quiz Prerequisites on them, and avoid essay questions.

= Are administrators restricted by quiz chains? =

No. Users with the `manage_options` capability (administrators, and super admins on multisite) and LearnDash admin users bypass every quiz chain: no chain quiz is locked for them, they are never redirected, and their own attempts don't move or complete any chain. To see what a student sees, test with a student account. The `ldae_progression_bypass_user` filter changes who bypasses (return false to test chains as an administrator).

LearnDash's own Linear course progression is separate from this plugin. To let administrators open steps out of order there too, use LearnDash's setting for admin users (LearnDash LMS > Settings > General, "Bypass Course limits" or similar, depending on your LearnDash version).

= Can I limit how many rounds a student gets in a quiz chain? =

Yes, separately for each chain type: "Maximum rounds per lesson quiz chain", "Maximum rounds per topic quiz chain" and "Maximum rounds per cross-lesson quiz chain" in the Conditional quiz progression settings. 0 (the default) means unlimited. A round ends when the student fails the last quiz of the chain; the results screen tells them how many rounds they have left.

When a student fails the last quiz of their final round, the chain locks: its quizzes redirect to the lesson (for cross-lesson chains, the first lesson of the chain) with a message asking them to contact their instructor, attempts no longer change anything, and nothing after the chain opens through the chain. To unlock it, open the student's profile, choose an option in the "Reset" dropdown next to the chain in "Quiz chain activity" and update the profile.

"Retake only" (locked chains) opens just the quiz you choose, once. The other quizzes of the chain stay locked. If the student passes it, the chain is passed as usual; if they fail it, the chain locks again straight away and they don't move on to the next quiz.

The "Reset" choices clear the rounds and the lock instead. Choosing the first quiz starts the chain over. Choosing a later quiz lets the student continue from that quiz: it becomes their current quiz, the other quizzes of the chain redirect to it, and it opens even though the earlier ones were not passed. Either way the rounds and the lock are cleared; LearnDash progress is not changed. Passing within the allowed rounds works as before.

Cross-lesson quiz chains: passing also uses a round. After passing, the chain's quizzes can be retaken only while rounds are left (each retake uses one); with 1 round they close as soon as the chain is passed. Resetting a passed chain in the student's profile reopens its quizzes for retakes without a limit. The message shown when retakes are closed can be changed in "Retakes closed message (passed, no rounds left)"; "Locked quiz chain message (all rounds failed)" is used only when a chain locks after failed rounds.

The message students see when a chain locks can be changed in "Locked quiz chain message" in the Conditional quiz progression settings. Use {rounds} for the number of rounds; leave it empty to show the default message.

Per lesson: each chain box on the lesson edit screen ("Quiz chain", "Topic quiz chain", "Cross-lesson quiz chain") has a "Maximum rounds" field. Leave it empty to use the site setting, enter a number to override it for that chain, or 0 for unlimited. A cross-lesson chain uses the value of the first lesson in the chain (course order) that has one. The `ldae_chain_max_cycles` filter runs last and can change any limit.

= Who can use the importer? =

Users with the `manage_options` capability (administrators) by default. Change it with the `ldae_import_capability` filter.

= Can I customise the plugin? =

Yes, with these filters:

* `ldae_supported_answer_types` - answer types that get explanations (default `array( 'single' )`).
* `ldae_allowed_explanation_html` - allowed inline HTML, as a `wp_kses()` array.
* `ldae_user_can_view_explanations` - final decision on who may load the end-of-quiz explanations.
* `ldae_user_can_view_question_explanations` - final decision on who may load one question's explanations after "Check".
* `ldae_settings_sections`, `ldae_settings_fields`, `ldae_settings_field_types` - add sections, settings and setting types to the settings page.
* `ldae_get_setting` - override a setting value in code.
* `ldae_quiz_fields` - add choices to the per-quiz "Answer explanations" box (settings marked `per_quiz` get one automatically).
* `ldae_quiz_settings` - override the effective settings of a quiz in code.
* `ldae_progression_countdown` - seconds before the results screen moves to the next step (default 10; 0 turns the automatic move off).
* `ldae_progression_force_lesson_completion` - return false to only complete chain lessons (and topics of topic chains) when LearnDash's own rules (timer, video) allow it.
* `ldae_chain_message` - change a results-screen pass or fail message of a quiz chain; receives the message, the chain type ('lesson', 'topic' or 'cross'), the message ('pass', 'pass_partial', 'fail_next' or 'fail_last' on the results screen; 'notice_next', 'notice_retry', 'notice_order', 'notice_blocked' or 'notice_skipped' on pages), the placeholder values and whether the administrator's own message is used.
* `ldae_chain_max_cycles` - maximum rounds of a chain; receives the limit from the settings, the chain type ('lesson', 'topic' or 'cross'), the course ID and the lesson ID (the first lesson for cross-lesson chains). 0 = unlimited.
* `ldae_progression_bypass_user` - whether a user bypasses every quiz chain (default: administrators and LearnDash admin users).
* `ldae_cross_progression_lock_following` - return false to let students open lessons after a cross-lesson chain before passing it (default true).
* `ldae_cross_progression_countdown` - seconds before the results screen of a cross-lesson chain quiz moves on by itself (default 0: students click the button).
* `ldae_topic_progression_countdown` - seconds before the results screen of a topic chain quiz moves on by itself (default 0: students click the button).
* `ldae_settings_capability` - capability required for the settings page (default `manage_options`).
* `ldae_allow_guest_explanations` - whether guests may load explanations for a quiz.
* `ldae_enqueue_frontend` - load the frontend assets on custom pages that display a quiz.
* `ldae_builder_root_selectors` - CSS selectors of the Quiz Builder container.
* `ldae_import_capability` - capability required for the importer.

= How do exam versions work? =

For courses that must rotate several versions of a final exam (for example a state that requires four exam versions to be rotated), add each version to the course as its own quiz, then type the same name (for example "Final exam") in the "Exam versions" box of each of them, and turn on "Rotate exam versions" in LearnDash LMS > Quiz Answers Extender.

* The first time a student opens the exam, one version is chosen at random. The other versions send the student to theirs.
* Fail it: if attempts are left, the next attempt is a different version, chosen at random from the versions the student has not had yet. With four versions and two attempts, a student who first got Final 2 gets Final 1, Final 3 or Final 4 next.
* Optional waiting period ("Wait before the next attempt", in hours, default 0 = none): after a failed attempt with attempts left, the student must wait that long (for example 24 hours) before the next attempt. Meanwhile every version's quiz sends them to the course page (or to the lesson of their next version, when it has its own lesson) with a notice saying when the next attempt opens. An administrator can end a student's wait early in their profile.
* Fail the last allowed attempt ("Attempts allowed per exam", default 2): the exam locks and the student is sent to the course page with a message, until an administrator resets it in the student's profile (Exam versions).
* Pass: the other versions are completed for the student, the way an administrator marks a quiz complete, so LearnDash can complete the course. The student moves on to the step after the exam. A passed exam can't be taken again, not even the version that was passed: every version sends the student to the step after the exam with a notice, until an administrator resets the exam in the student's profile.

*Lessons.* The versions can sit together in one lesson (or directly in the course), or each in its own lesson, for example a proctor form lesson for each version:

    Proctor Form Final Exam 1   (lesson)
     └─ Final Exam 1            (quiz)
    Proctor Form Final Exam 2   (lesson, topics allowed)
     └─ Final Exam 2            (quiz)

A lesson whose only quiz is one version belongs to that version. Students reach only the lesson of their own version (the other versions' lessons, topics and quizzes send them there), each new attempt starts at the lesson of the new version, and passing completes the other versions' lessons and their topics as well, so the course can be completed.

*Messages.* The pass and fail messages on the quiz results screen and the notices on exam and course pages can be changed in "Exam messages" (Exam versions settings), each with a text, background and accent color and a live preview, like the quiz chain messages. Placeholders: {exam}, {quiz}, {next}, {passed}, {attempt}, {attempts}, {attempts_left}, {course}, and for the waiting period {wait}, {available} and {time_left}. Leave a box empty to keep the built-in message.

*Supported course structures.* All versions in one lesson (placed directly in it, or one per topic); each version in its own lesson, with or without topics (for example a proctor form lesson per version); or versions placed directly in the course. A lesson belongs to a version only when that version is its only quiz. The settings page shows these layouts in "How exam versions work". Versions must be in the same course, and a quiz in a quiz chain is never used as a version.

Pass or fail comes from LearnDash, using each quiz's passing score; real attempts and scores are never changed. Under Linear progression the student's version opens once the step before the exam is complete. Administrators are not restricted (test with a student account). Quizzes that are part of a quiz chain are never used as exam versions. Don't limit retakes on the versions in LearnDash, so a reset can give a student any version again.

A student's profile shows "Exam versions": the versions they took with pass or fail and score, attempts used, the status, and a "Reset" box that clears their attempts and lock (a new version is then chosen from all versions), and, while the student waits after a failed attempt, the time the next attempt opens and an "End the wait now" box. Every step also appears in "Quiz chain activity" on the profile. Filters: `ldae_exam_rotation_attempts` (attempts allowed), `ldae_exam_rotation_pick` (the version chosen), `ldae_exam_rotation_wait` (waiting period in seconds) and `ldae_exam_rotation_message` (messages shown to students).

= How does the random final exam work? =

For a course that ends with two exam lessons, "Final Exam 1" and "Final Exam 2" (both empty in the course builder), and a pool of standalone exam quizzes that are not in the course builder.

1. Edit the Final Exam 1 lesson and turn on "This lesson is Final Exam 1 of a random final exam" in the "Random final exam" box.
2. Choose the Final Exam 2 lesson, tick the exam quizzes (at least two), optionally set "Attempts allowed on Final Exam 2" (0 = unlimited, 1 = one try), and update the lesson. The box says "Ready." when everything is set.
3. On the exam quizzes, leave LearnDash's "Restrict quiz retakes" off and set the passing score.

The exam appears in both lessons on its own (the `[random_final_exam]` shortcode is optional). One random final exam per course.

The exam works only in the course named at the top of the box. If LearnDash's shared course steps are on and the same lesson is in several courses, each course has its own settings: open the lesson from the course you want (or use the links under "This lesson is also in"), then turn the exam on there. In every other course the lesson and the exam quizzes work as usual.

* Final Exam 1: one quiz of the pool at random, saved so a refresh never changes it. One attempt. Pass: both exam lessons are completed. Fail: Final Exam 1 is completed anyway, so Final Exam 2 opens. The results screen shows a button to the next step.
* Final Exam 2 (only after a failed Final Exam 1): a different quiz at random. Pass: the lesson is completed. Fail: "You didn't pass this exam, so you cannot go ahead." The same quiz can be retaken until passed, or until the allowed attempts are used, when the exam locks until you reset the student. Steps after Final Exam 2 stay locked until the exam is passed.
* Mark Complete, Restart Quiz and Continue are hidden on the exam lessons, and exam quiz pages send students to their exam lesson. Administrators are never assigned a quiz; test with a student account.
* While an exam is being taken, LearnDash's "Previous Lesson" and "Next Lesson" buttons are disabled, so students can't leave the exam by mistake. They work again when the results are shown.
* Messages, notices and the exam card heading, with their colors, are edited in LearnDash LMS > Quiz Answers Extender > Random final exam (placeholders {course}, {exam1}, {exam2}, {attempts}), which also has "Move on automatically after the result" (seconds, default 0 = never).

To give a student new exams, reset their LearnDash progress for the two exam lessons and tick "Reset" in the "Random final exam" table on their profile. Filters: `ldae_random_final_exam_pick`, `ldae_random_final_exam_attempts`, `ldae_random_final_exam_message`, `ldae_random_final_exam_next_url`, `ldae_random_final_exam_countdown`, `ldae_random_final_exam_lock_following`, `ldae_random_final_exam_lock_navigation`, `ldae_random_final_exam_quiz_shortcode`, `ldae_random_final_exam_auto_insert`, `ldae_random_final_exam_configs` and `ldae_random_final_exam_config` (set up an exam in code).

= How do carry-forward quizzes work? =

For quizzes that require every question of a subset to be answered correctly (for example a state rule of 100% on chapter quizzes) without retaking the whole quiz. Turn on "Carry correct answers forward" in LearnDash LMS > Quiz Answers Extender, then tick "Carry correct answers forward" in the box on each quiz's edit screen.

Example: a quiz with 20 questions and "Display subset of questions" set to 10.

* Round 1: 10 questions at random. The student answers 6 correctly: 6 of 10.
* Round 2: 4 new questions (one for each missing correct answer), chosen at random from the 10 they have not had. 1 correct: 7 of 10.
* Round 3: 3 new questions. All correct: 10 of 10, and the quiz is passed.

Correct answers are kept until the student passes. On a pass the quiz is marked complete for the student (by LearnDash, or by the plugin if LearnDash didn't). After that the student can still open and retake the quiz for practice: a notice says they have already passed it and don't need to take it again, and a retake changes nothing. Students who completed the quiz before carry-forward was turned on count as passed. A question is never given twice while unseen questions are left; once every question has been seen, questions answered incorrectly come back, the ones given longest ago first. Questions answered correctly never come back.

Set up each quiz with "Display subset of questions" on (Custom Question Ordering, Random Order), a passing score of 100% and "Statistics" on; the quiz box checks these. With a 100% passing score LearnDash passes a round exactly when the required number is reached, so LearnDash completes the quiz in the course the normal way; each round is a normal LearnDash attempt with its own score, and attempts and scores are never changed. A bank of at least three times the subset number is suggested. Each round is graded by LearnDash on exactly the questions the student was given, so its statistics hold only those questions. The student's profile shows the running total per quiz with a Reset and a "View report" link: a printable report (Print / Save as PDF) of every round, with each question asked, the student's answer, the correct answer and the result. Quizzes in a quiz chain or used as exam versions are left to those features, and essay questions are never put in the bank. Messages and colors can be changed in "Carry-forward messages". Filters: `ldae_carry_forward_target`, `ldae_carry_forward_round_size`, `ldae_carry_forward_bank`, `ldae_carry_forward_message`.

= What happens to my data when I delete the plugin? =

Nothing you set up is lost. Deleting the plugin keeps its settings, each quiz's own choices, lesson, topic and cross-lesson quiz chains, answer explanations and students' chain progress, so deleting and re-installing (for example to update) changes nothing. Only short-lived temporary data is cleared.

To remove everything for good, switch on "Delete all plugin data when the plugin is deleted" under Plugin data in LearnDash LMS > Quiz Answers Extender before deleting the plugin. LearnDash's own quizzes, questions, attempts and scores are never touched. (`define( 'LDAE_DELETE_EXPLANATIONS_ON_UNINSTALL', true );` in `wp-config.php` still removes only the answer explanations.)

= How do I update without deleting? =

Go to Plugins > Add New > Upload Plugin and upload the new zip. WordPress offers "Replace current with uploaded" - choose it. The plugin is replaced in place and nothing runs on removal.

== Changelog ==

= 1.0.43 (December 23, 2026) =
* Random final exam: LearnDash's "Previous Lesson" and "Next Lesson" buttons (below the lesson and in the Focus Mode header) are disabled and greyed out as soon as the student clicks "Start Quiz", so nobody leaves the exam by mistake. They work again when the results are shown, or if the quiz did not start.
* Random final exam: more space between the exam and the lesson buttons below it, on both exam lessons.
* New filter: `ldae_random_final_exam_lock_navigation` (return false to keep the buttons active during the exam).
* Other lessons, explanations, quiz chains, exam versions, carry-forward quizzes, students' progress and LearnDash attempts and scores are not changed.

= 1.0.42 (December 22, 2026) =
* Fixed: Random final exam showed "Please enroll in this course to take this exam." to enrolled students, with a button to another course (for example an old draft), when the exam lesson was in more than one course. The exam now uses the course being edited, not the lesson's first course.
* Random final exam: the settings now belong to one lesson in one course. The exam, the locked steps, the hidden Mark Complete button and the quiz redirects apply only in the courses where it is turned on; the same lessons and quizzes in other courses work as usual.
* The "Random final exam" box names the course it is for and links to the settings of the other courses the lesson is in, with "exam on" or "exam off".
* Fixed: every quiz in the "Exam quizzes" list could be marked "in a course". The list now checks each quiz and names its courses.
* An attempt at an exam quiz made in another course is not counted for the exam.
* Update: an exam saved for the wrong course moves to the published course that has both exam lessons, when there is exactly one. Otherwise an admin notice asks you to set it up for the right course.
* Explanations, quiz chains, exam versions, carry-forward quizzes, students' progress and LearnDash attempts and scores are not changed.

= 1.0.41 (December 18, 2026) =
* New: Random final exam. Turn it on in the new "Random final exam" box on the Final Exam 1 lesson's edit screen, choose the Final Exam 2 lesson and tick the exam quizzes (standalone quizzes, not in the course builder). The box checks the setup and says "Ready." when it is complete. One random final exam per course.
* Final Exam 1: each student gets one exam quiz at random, saved so a refresh never changes it. One attempt. A pass completes both exam lessons; a fail completes Final Exam 1 so Final Exam 2 opens under Linear progression.
* Final Exam 2 (only after a failed Final Exam 1): a different exam quiz chosen at random, never the Final Exam 1 quiz. Retakes of the same quiz until passed, or set "Attempts allowed on Final Exam 2" (for example 1): after the last failed attempt the exam locks with "Please contact your instructor" until an administrator resets the student. Every lesson, topic and quiz after Final Exam 2 stays locked until the exam is passed.
* The exam appears in both lessons on its own, in a white card with the lesson name, "Ready to begin your exam?" and a large Start Quiz button. The [random_final_exam] shortcode is optional.
* Results screen message with a button (Go to Final Exam 2, Continue, Retake the exam or Back to the course); no automatic move unless "Move on automatically after the result" is set (seconds). LearnDash's Mark Complete, Restart Quiz and Continue buttons are hidden on the exam lessons, and exam quiz pages redirect students to their exam lesson.
* New "Random final exam" section in LearnDash LMS > Quiz Answers Extender: every message, notice and the exam card heading can be changed, each with text, background and accent colors and a live preview. Placeholders: {course}, {exam1}, {exam2}, {attempts}.
* Student profile: "Random final exam" table with the assigned quizzes, results, attempts and a Reset box per course. Events appear in "Quiz chain activity".
* New filters: `ldae_random_final_exam_configs`, `ldae_random_final_exam_config`, `ldae_random_final_exam_pick`, `ldae_random_final_exam_attempts`, `ldae_random_final_exam_message`, `ldae_random_final_exam_next_url`, `ldae_random_final_exam_countdown`, `ldae_random_final_exam_lock_following`, `ldae_random_final_exam_quiz_shortcode`, `ldae_random_final_exam_auto_insert`.
* Readme: the description is now a short overview; how each feature works (quiz chain types with diagrams, exam versions, random final exam, carry-forward quizzes) is in the FAQ.
* Admin screens: em dashes removed from the importer and the question editor.
* Nothing changes until a random final exam is set up; existing explanations, quiz chains, exam versions and carry-forward quizzes are not affected.

= 1.0.40 (December 16, 2026) =
* Fixed: a carry-forward round saved with more questions than the student still needs (for example 7 questions when 6 correct answers are missing) is trimmed to the questions still needed, and a question already answered correctly is taken out of a saved round and replaced. Checked against LearnDash 5.3.3.2.
* Fixed: the plugin now changes LearnDash's quiz question list last (priority 9999 instead of 20), so another add-on that also changes the list can no longer replace the student's round.
* New: the quiz box warns when LearnDash would load the questions without asking the plugin (Quiz Builder off, or LearnDash's quiz questions data upgrade not run) and lists any other code that changes the question list after the plugin.
* New: the student's profile table shows the size of the current round and how many questions LearnDash last loaded for the student (quiz page or quiz data request).

= 1.0.39 (December 16, 2026) =
* Fixed: a carry-forward round could show more questions than the student needed (for example "Answer the 6 questions below" with 7 questions on the page). LearnDash 5.1.6+ rebuilds a resumed quiz from the quiz's full question list and tops it up to the "Display subset" number; on the quiz page that list now holds only the student's round, so the page shows exactly the round's questions. This also stops a resumed page from bringing back questions of an earlier round.
* Changed: loading a carry-forward quiz page (or LearnDash's quiz data request) starts the student's next round when none is saved yet. Submitting a quiz never starts one. Quizzes with "Display subset of questions" off are still left alone.

= 1.0.38 =
* Fixed: carry-forward rounds with fewer questions than the "Display subset" number were graded by LearnDash 5.3.3+ as if the missing questions were unanswered (for example 1 correct out of a 1-question round recorded as 1 out of 5, 20%). LearnDash now grades, scores and records exactly the questions of the round: a perfect round is 100%, LearnDash passes and completes the quiz itself, and its Statistics show only the questions asked.
* Fixed: the plugin no longer completes a carry-forward quiz itself unless LearnDash passed the round, so no extra "0 out of 0 (m)" entry is added to the student's quizzes.
* Fixed: an attempt from an old tab in which no question of the current round was answered no longer uses up the round.
* New: carry-forward report per student and quiz (student profile > Carry-forward quizzes > View report): every round with each question asked, the student's answer, the correct answer and the result, with a Print / Save as PDF button. Rounds taken before this version show their totals only.
* New: filter `ldae_carry_forward_full_list_actions`.

= 1.0.37 =
* New: carry-forward quizzes: on a pass the quiz is marked complete for the student. LearnDash normally does this itself; if it didn't, the plugin completes the quiz the way an administrator marks it complete, and the lesson it is placed in when every step of that lesson is done.
* New: after passing, the student can still open and retake the quiz (LearnDash's normal quiz), with the notice "You have already passed this quiz, so you don't need to take it again." A retake doesn't change the result; its results screen says so. Both messages are editable with colors in "Carry-forward messages".
* Changed: students who already completed a quiz in LearnDash before carry-forward was turned on count as passed, so no rounds start for them. A Reset in the student's profile still starts them again with rounds.

= 1.0.36 =
* New: carry-forward quizzes, off by default. Turn on "Carry correct answers forward" in LearnDash LMS > Quiz Answers Extender, then tick it in the new box on a quiz. The quiz's "Display subset of questions" number becomes the number of correct answers required and all its questions the bank. Correct answers are carried forward until the student passes; after a fail the next round has only as many questions as are still needed, chosen at random from questions the student has not had yet. When every question has been seen, questions answered incorrectly come back, oldest first. Correct ones never come back.
* New: the quiz box checks the LearnDash settings carry-forward needs (subset on, passing score 100%, Statistics on, bank size) and warns about quiz chains and exam versions.
* New: results screen messages after each round (with a "Start the next round" button; Restart is hidden) and a notice on the quiz from the second round on, editable with colors in "Carry-forward messages". "How carry-forward works" guide on the settings page.
* New: "Carry-forward quizzes" table on the student profile (correct answers, questions given, each round) with a Reset.
* New: filters `ldae_carry_forward_target`, `ldae_carry_forward_round_size`, `ldae_carry_forward_bank`, `ldae_carry_forward_message`.

= 1.0.35 =
* New: "How exam versions work" guide under "Rotate exam versions" in LearnDash LMS > Quiz Answers Extender, like the quiz chain guides. It shows the supported course structures (all versions in one lesson, each version in its own lesson with or without topics, versions placed directly in the course), what the first attempt, a fail, the last fail and a pass do, and which structures are not supported. Display only; nothing changes for students.

= 1.0.34 =
* New: exam versions: "Wait before the next attempt" setting (hours, 0 to 720, default 0 = no wait) in LearnDash LMS > Quiz Answers Extender > Exam versions. After a failed attempt with attempts left, the student must wait that long before the next attempt. Until then every version's quiz sends them to the course page, or to the lesson of their next version when it has its own lesson, with a notice saying when the next attempt opens. Attempts submitted during the wait are not counted (LearnDash still records them). The waiting period also covers attempts failed before this update, and changing the setting applies to students who are already waiting.
* New: two exam messages with colors: the fail message shown when a wait applies, and the notice shown while waiting. Placeholders {wait}, {available} and {time_left}.
* New: the student profile's "Exam versions" table shows when the next attempt opens, the status "Waiting for the next attempt", and an "End the wait now" box that ends the wait without resetting attempts.
* New: filter `ldae_exam_rotation_wait` (waiting period in seconds).
* Changed: tested up to WordPress 7.2.

= 1.0.33 =
* New: exam versions can each sit in their own lesson (for example a proctor form lesson per version, with or without topics). A lesson whose only quiz is one version belongs to that version: the other versions' lessons and topics send the student to the lesson of their own version, each new attempt starts at that version's lesson, Linear progression opens the student's own lesson without the other versions' lessons, and passing also completes the other versions' lessons and topics so the course can be completed. Versions that share one lesson work as before.

= 1.0.32 =
* New: editable exam version messages with colors. In LearnDash LMS > Quiz Answers Extender > Exam versions, "Exam messages" holds the four messages of the quiz results screen (pass, fail with attempts left, fail on the last attempt, attempt on another student's version) and the four page notices (attempt number, sent to your own version, exam locked, exam already passed). Each has a text, background and accent color with a live preview. Placeholders {exam}, {quiz}, {next}, {passed}, {attempt}, {attempts}, {attempts_left}, {course}. Empty boxes and unchanged colors keep the built-in messages, so nothing changes for students until you edit them.

= 1.0.31 =
* Changed: exam versions: once a student passes the exam, no version can be taken again, including the version they passed. Every version now sends them to the step after the exam with the notice "You have already passed this exam, so it can't be taken again.", and LearnDash's Restart button is hidden on the results screen after a pass. An administrator can still reset the exam in the student's profile.

= 1.0.30 =
* New: exam versions (random rotation), off by default. Give several quizzes of a course the same name in the new "Exam versions" box on the quiz edit screen; each student then gets one version at random, and after a fail their next attempt is a different version they have not had yet, also chosen at random. New settings "Rotate exam versions" and "Attempts allowed per exam" (default 2) in LearnDash LMS > Quiz Answers Extender. After the last failed attempt the exam locks until an administrator resets it in the student's profile (new "Exam versions" table). Passing completes the other versions so the course can be completed. Messages on the quiz results screen and on the student's exam page.
* New: filters `ldae_exam_rotation_attempts`, `ldae_exam_rotation_pick`, `ldae_exam_rotation_message`.

= 1.0.29 =
* New: color options for every pass and fail message and page notice of each quiz chain type. In LearnDash LMS > Quiz Answers Extender > Conditional quiz progression, each message box in "Lesson / Topic / Cross-lesson quiz chain messages" now has a text color, a background color and an accent color (left border, icon and button), with a live preview. Each picker starts on the built-in color of that message, and its "Default" button goes back to it. Colors apply on the quiz results screen and on lesson, topic and quiz page notices. Only colors you change are saved, so nothing changes for students until you pick a different color.
* New: `ldae_chain_message_colors` and `ldae_chain_message_style_vars` filters.

= 1.0.28 =
* New: the page notices of every quiz chain type can be edited too, in the same "... quiz chain messages" settings (under "Notices on lesson, topic and quiz pages"): the notice on the next topic or lesson after a fail (topic and cross-lesson chains), on the lesson, first topic or first lesson when a new round starts, on the student's current quiz, topic or lesson when they try to open another one, on the current lesson when they try to open a lesson after a cross-lesson chain, and on a quiz that was completed by passing another quiz of the chain. New placeholders {topic} and {passed}. Empty boxes keep the built-in notices, so nothing changes until you enter a message. Buttons and links are unchanged.

= 1.0.27 =
* New: editable pass and fail messages for every quiz chain type. In LearnDash LMS > Quiz Answers Extender > Conditional quiz progression, "Lesson quiz chain messages", "Topic quiz chain messages" and "Cross-lesson quiz chain messages" each have four messages shown on the quiz results screen: passed, passed with other lesson steps still unfinished, failed (moves on to the next quiz, topic or lesson) and failed the last one (a new round starts). Placeholders: {quiz}, {next}, {lesson} and {rounds_left}. Plain text; line breaks are kept. Empty boxes keep the built-in messages, so nothing changes until you enter a message.
* New: `ldae_chain_message` filter.

= 1.0.26 =
* Maintenance release after a full code, security and WordPress coding standards review. No changes to features, settings, stored data or behaviour.
* Security hardening: the textarea setting's rows attribute is now escaped on output.
* Translation: added a missing translators comment for a plural string in the lesson chain box.
* Code quality: a lesson box save call that shared a line with a closing brace is now on its own line.
* Readme: shorter short description (under the 150-character limit of the WordPress.org readme parser).
* Readme: new "Conditional quiz progression" section in the description, explaining the three chain types with diagrams, rounds and retakes, messages, and the administrator tools.
* Fix: expected answers of the explanation requests (quiz not completed yet, answer not graded yet, explanations off for the quiz) are returned with HTTP 200 instead of 403, so browsers no longer log them as console errors. Access rules and retries are unchanged.

= 1.0.25 =
* New: "Retakes closed message (passed, no rounds left)" setting. Replaces the message students see when they already passed a cross-lesson quiz chain, have no rounds left and try to open or retake one of its quizzes. Leave it empty to keep the default message.
* Changed: the "Locked quiz chain message" setting is now labelled "(all rounds failed)", to make clear it is used when a chain locks after failed rounds, not after a pass.

= 1.0.24 =
* Fix: cross-lesson quiz chains with a round limit no longer allow unlimited retakes after the chain is passed. Passing now uses a round: after passing, the chain's quizzes can be retaken only while rounds are left, and each retake uses one. With 1 round the quizzes close as soon as the chain is passed (pages redirect to the lesson with a notice, and LearnDash's Restart button is hidden on the results screen). Unlimited chains (0) are unchanged.

= 1.0.23 =
* New: "Retake only" in the Reset dropdown of a locked quiz chain (student profile, Quiz chain activity). It opens just the chosen quiz, once: the other quizzes of the chain stay locked, passing it passes the chain as usual, and failing it locks the chain again without moving on to the next quiz. Works for lesson, topic and cross-lesson chains.
* Changed: the Reset dropdown groups its choices into "Allow one retake" (locked chains only) and "Reset the chain (new rounds)". The reset choices work as before.

= 1.0.22 =
* Changed: administrators (and LearnDash admin users) now bypass every quiz chain: lesson, topic and cross-lesson chains never lock, redirect or show chain notices to them, and their own quiz attempts don't move any chain. Students are not affected. New filter `ldae_progression_bypass_user`.

= 1.0.21 =
* New: "Locked quiz chain message" setting (Conditional quiz progression). Replaces the message students see when a lesson, topic or cross-lesson quiz chain locks after their final round, on the results screen and on the lesson they are sent to. Use {rounds} for the number of rounds; line breaks are kept. Leave it empty to keep the default message.
* New: "How this chain works" guides under each quiz chain switch on the settings page and in each lesson's chain box. Each shows the course structure the chain type is made for (lesson with quizzes, topics with quizzes, or consecutive lessons with quizzes) and what failing and passing do.
* Changed: the Conditional quiz progression section introduction now describes all three chain types and how to choose between them.

= 1.0.20 =
* New: maximum rounds per chain, set separately for lesson, topic and cross-lesson quiz chains (default 0 = unlimited), with a "Maximum rounds" field in each lesson's chain box to override the site setting for that chain. When a student fails the last quiz of their final round, the chain locks until an administrator resets it in the student's profile ("Reset" in Quiz chain activity), choosing the quiz the student continues from. New filter `ldae_chain_max_cycles`.

= 1.0.19 =
* Cross-lesson quiz chains: a lesson whose topics hold no quiz now uses the first quiz placed directly in the lesson as its chain quiz.
* Cross-lesson quiz chains: until a student passes a chain, the lessons after it (with their topics and quizzes, and quizzes placed directly in the course) redirect to the student's current chain lesson, whatever the course's progression setting. New filter `ldae_cross_progression_lock_following`.
* Topic and cross-lesson quiz chains: passing completes every topic and lesson in one LearnDash progress update that also re-states steps already complete, so the topic of the quiz just passed stays complete; anything missing is completed on the student's next request.
* All quiz chain types: completing lessons and topics now always sends LearnDash the student's full stored course record with the new steps added (one shared helper), so a chain can no longer make steps completed elsewhere in the course (by LearnDash or another chain) incomplete again. Fixes topics becoming incomplete when lesson, topic and cross-lesson quiz chains are used in the same course.
* Topic and cross-lesson quiz chains: no countdown on the results screen; students move on with the button, and LearnDash's own "Continue" button leads to the same place.

= 1.0.18 =
* New: topic-based conditional quiz progression (off by default). In lessons whose topics each contain a quiz, failing a topic quiz leads the student to the next topic, failing the last one leads back to the first topic, and passing any topic quiz completes every topic and topic quiz of the lesson and the lesson itself, and leads to the next lesson. Students move on with a button (no countdown).
* New: cross-lesson conditional quiz progression (off by default). Consecutive lessons that hold a quiz (in a topic or placed directly in the lesson) form a chain: failing a lesson's quiz leads to the next lesson of the chain, failing the last one leads back to the first, and passing any of them completes every lesson, topic and quiz of the chain and leads to the lesson after it. Lessons after the chain stay locked until the student passes. Lessons using a lesson or topic quiz chain take priority and are never part of a cross-lesson chain.
* New: "Topic quiz chain" and "Cross-lesson quiz chain" boxes on the lesson edit screen, and chain information in the quiz "Answer explanations" box.
* Fix: the quiz "Answer explanations" box no longer shows "Quiz 0 of N" for quizzes inside a topic of a lesson with a quiz chain.

= 1.0.17 =
* Changed: quiz chain notices use clear status colours and icons: red for a failed quiz, green for a pass, amber for a locked attempt, blue for information.

= 1.0.16 =
* Fix: after a student's progress was reset (for example for a retest), passing the first chain quiz on the first attempt did not complete the other quizzes and the lesson. Resets are now detected from all chain quizzes and the lesson, so a fresh round always starts.

= 1.0.15 =
* Fix: passing (or failing) a later quiz in a chain did nothing because LearnDash's final "quiz completed" save was still blocked by Linear progression. Linear is now relaxed for every LearnDash quiz request of the student's current chain quiz, so the attempt is saved and the chain continues (other quizzes completed, lesson completed).
* New: "Quiz chain activity" on a student's profile (administrators) shows each chain's status and what happened on every attempt.

= 1.0.14 =
* Changed: after passing a chain quiz, "Continue" (LearnDash's button, the plugin's button and the countdown) goes to the next lesson of the course instead of back to the same lesson.

= 1.0.13 =
* Fix: after failing a chain quiz, LearnDash showed "Please go back and complete the previous quiz" on the next quiz. The student's current quiz now opens (and is graded) under Linear progression, while earlier and later quizzes stay locked.

= 1.0.12 =
* Fix: deleting the plugin no longer removes your setup. Settings, per-quiz choices, lesson quiz chains, explanations and students' chain progress are kept, so re-installing changes nothing.
* New: "Delete all plugin data when the plugin is deleted" switch (off by default) under Plugin data on the settings page.

= 1.0.11 =
* Changed: quiz chains are strictly forward-only. During a round only the student's current quiz opens; earlier and later quizzes are locked (redirects, no-cache headers, hidden Restart button).
* Changed: a failed quiz is no longer marked complete to open the next one; the next quiz is opened through LearnDash's `learndash_previous_step_completed` filter.
* New: attempts on a locked quiz are recorded by LearnDash but ignored by the chain.

= 1.0.10 =
* Fix: passing a chain quiz now completes the lesson even when a lesson timer or video progression setting would block LearnDash's normal completion (lessons with an assignment still wait for it).
* Changed: after the lesson is completed, students move to LearnDash's own next step (the next available topic or lesson, or the course completion page) instead of always the next lesson.

= 1.0.9 =
* Changed: conditional progression now uses quiz chains set per lesson (any number of quizzes, course builder order) instead of quiz pairs. Lessons with a 1.0.8 pair are switched to chains automatically.
* New: passing any chain quiz completes the lesson (when LearnDash allows it) and moves the student to the next lesson after a 10-second countdown that stops on "View Questions".
* New: chain order is enforced in each round, so earlier completions cannot be used to skip ahead.

= 1.0.8 =
* New: conditional quiz progression for paired quizzes in a lesson (pass Quiz 1 to complete Quiz 2; fail it to continue to Quiz 2; fail Quiz 2 to return to the lesson and retake Quiz 1).
* New: "Conditional quiz progression" section on the settings page (off by default) and a pair field in the quiz "Answer explanations" box.

= 1.0.7 =
* New: per-quiz "Answer explanations" box: each quiz can follow the site defaults, use LearnDash's default behavior, or choose explanations at the end, after each question, or both, and which answers get an explanation.
* Changed: the settings page now describes its options as site defaults; "Explanations to show" is dimmed while both feedback switches are off.
* Changed: scripts and styles are versioned by file date, so updates always load fresh files.

= 1.0.6 =
* New: "Explanations to show" setting: explanations for all answer options (default, as before) or only for the option the student selected. Applies to both feedback modes.
* Fix: browsers and caches now load the updated scripts and styles.

= 1.0.5 =
* New: settings page (LearnDash LMS > Quiz Answers Extender) with switches for each feature.
* New: show answers and explanations right after the student clicks "Check" (off by default).
* New: the end-of-quiz explanations can be turned off (on by default, as before).
* Fix: the correct answer the student did not pick is now labelled "Why this is correct" instead of "Explanation".

= 1.0.4 =
* Changed: the plugin is renamed to "Quiz Answers Extender & Bulk Import for LearnDash" (slug and text domain `quiz-answers-extender-bulk-import-for-learndash`). Features, settings, hooks and stored data are unchanged; explanations saved by earlier versions keep working.

= 1.0.3 =
* New: the plugin can only be activated when LearnDash LMS is active, with a clear message otherwise.

= 1.0.2 =
* Fix: when LearnDash's legacy question editor saves a question under a new question ID, the explanations now follow the question instead of staying on the old ID. LearnDash's editor URLs are not changed.
* New: explanations of a question that LearnDash re-created under a new ID are recovered automatically when the question's quiz, title and answers are unchanged.

= 1.0.1 =
* Fix: explanations entered in LearnDash's legacy question editor were not saved for questions that have no LearnDash question post. They are now saved, shown again after updating, and displayed on the results review.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.43 =
Random final exam: the "Previous Lesson" and "Next Lesson" buttons are disabled while a student is taking the exam, with more space below the exam. No settings to change; clear your site and CDN cache after updating.

= 1.0.42 =
Fixes the Random final exam asking enrolled students to enroll when the exam lesson is in several courses. The exam now works only in the courses where you turn it on. Check the course named in the "Random final exam" box after updating.

= 1.0.41 =
Adds the Random final exam: two exam lessons with quizzes drawn at random from a pool, set up in the Final Exam 1 lesson's box, with editable messages and colors. Nothing changes until you set one up.

= 1.0.40 =
Carry-forward quizzes: saved rounds larger than needed are trimmed, the round can no longer be replaced by another add-on, and new checks show when LearnDash loads questions without the plugin.

= 1.0.39 =
Fix for carry-forward quizzes: a round now shows exactly the questions the student still needs, also when LearnDash resumes the quiz page.

= 1.0.38 =
Important fix for carry-forward quizzes on LearnDash 5.3.3+: shorter rounds are now graded on their own questions (a perfect round is 100% and passes). Adds a printable per-student report.

= 1.0.37 =
Carry-forward quizzes: a pass marks the quiz complete, and passed students see a notice that they don't need to take the quiz again (retakes are still allowed).

= 1.0.36 =
Adds optional carry-forward quizzes: correct answers count toward the required total and each new round gives only the questions still needed. Off until you turn it on.

= 1.0.35 =
Adds a "How exam versions work" guide to the settings page. Nothing changes for students.

= 1.0.34 =
Adds an optional waiting period between exam attempts (for example 24 hours after a fail). Off until you set it; tested up to WordPress 7.2.

= 1.0.33 =
Exam versions can now each sit in their own lesson, for example a proctor form lesson per version.

= 1.0.32 =
Adds editable pass and fail messages and page notices, with colors, for exam versions. Nothing changes for students until you edit them.

= 1.0.31 =
A passed exam (exam versions) can no longer be retaken, including the version that was passed.

= 1.0.30 =
Adds optional exam versions: a random exam version per student and a different one after a fail. Off until you turn it on; existing quizzes and quiz chains are unchanged.

= 1.0.29 =
Adds text, background and accent color options for every quiz chain pass/fail message and page notice. Nothing changes for students until you pick a color.

= 1.0.28 =
Adds editable page notices (after a fail, new round, current step, completed quiz) for lesson, topic and cross-lesson quiz chains. Nothing changes for students until you enter a message.

= 1.0.27 =
Adds editable pass and fail messages for lesson, topic and cross-lesson quiz chains. Nothing changes for students until you enter a message.

= 1.0.26 =
Maintenance release after a full code and security review. No functional changes.

= 1.0.25 =
Adds a customisable message for passed cross-lesson chains whose retakes are closed.

= 1.0.24 =
Cross-lesson chains with a round limit now close their quizzes for retakes once the student has passed and has no rounds left.

= 1.0.23 =
Locked quiz chains can now be opened for a single retake of one quiz; failing it locks the chain again.

= 1.0.22 =
Administrators can now open every lesson, topic and quiz without quiz chain restrictions. Test chains with a student account.

= 1.0.21 =
Adds a customisable message for locked quiz chains and visual guides that explain each chain type. Nothing changes for students until you enter a custom message.

= 1.0.20 =
Adds an optional maximum number of rounds per quiz chain (lesson, topic and cross-lesson). Unlimited by default, so nothing changes until you set a limit.

= 1.0.19 =
Cross-lesson chains now accept quizzes placed directly in lessons and lock the lessons after a chain until it is passed. Fixes topics becoming incomplete when passing a chain, including when all three chain types are used in one course.

= 1.0.18 =
Adds optional topic-based and cross-lesson conditional quiz progression. Both are off until you turn them on; existing quizzes and lesson quiz chains are unchanged.

= 1.0.17 =
Failed-quiz notices are now shown in red instead of green.

= 1.0.16 =
Fixes passing on the first attempt after a progress reset having no effect.

= 1.0.15 =
Fixes passing a later chain quiz having no effect. Adds a chain activity panel to student profiles.

= 1.0.14 =
"Continue" after passing a chain quiz now goes to the next lesson.

= 1.0.13 =
Fixes the next chain quiz staying locked after a failed quiz.

= 1.0.12 =
Deleting and re-installing the plugin now keeps all your settings, quiz choices and lesson chains.

= 1.0.11 =
Strict forward-only quiz chains; failed quizzes are no longer marked complete. Test a chain lesson as a student after updating.

= 1.0.10 =
Chain lessons now complete reliably when a quiz is passed, and students move to the next available topic or lesson.

= 1.0.9 =
Quiz pairs become lesson quiz chains (switched on automatically for lessons with a pair). Check the chain order in each lesson's "Quiz chain" box.

= 1.0.8 =
Adds optional conditional progression for paired quizzes. Off until you turn it on; nothing changes for existing quizzes.

= 1.0.7 =
Adds per-quiz feedback settings. Existing quizzes keep using your current settings.

= 1.0.6 =
Adds the "Explanations to show" setting. Existing behavior is unchanged until you change it.

= 1.0.5 =
Adds a settings page and optional explanations after each question. Existing behavior is unchanged until you change the settings.

= 1.0.4 =
New plugin name and slug. No functional changes; existing explanations are kept.

= 1.0.3 =
Adds a LearnDash LMS requirement check on activation.

= 1.0.2 =
Explanations now stay with a question when LearnDash's legacy editor saves it under a new ID.

= 1.0.1 =
Fixes explanations not saving in the legacy LearnDash question editor.

= 1.0.0 =
Initial release.
