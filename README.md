# Booking extension: Exam planning by the trainer

Subplugin of [mod_booking](https://github.com/Wunderbyte-GmbH/moodle-mod_booking) (`bookingextension_examplanning`).

The trainer of a slot booking option plans the exams of all participants:

1. The trainer is the examiner. The option needs exactly one trainer.
2. The trainer assigns a clerk to every participant, from pools or single persons of
   [local_entities](https://github.com/Wunderbyte-GmbH/moodle-local_entities).
3. A draft plan is calculated in the background, respecting absences, the slots per day of each person and the
   planning period of local_entities.
4. The trainer adjusts the draft (move, swap, shuffle) and confirms it. Only then the bookings are created and the
   clerks are notified.
5. A booked plan can be taken back before its first exam: all bookings are cancelled and the plan is a draft again.

When the slots of the option change (duration, interval, buffer, validity), the times of an existing draft plan may no
longer fit. Such a plan can not be booked. Saving the clerks on the exam planning page, in the form or with "Change
clerk…", then saves the clerks and discards the draft plan, including changes made by hand; distribute again afterwards.
Instead, the draft plan can be repaired with "Move to…", until every exam has a slot that exists.

Participants of a planned option can not book a slot themselves.

## Distributing all exams at once

Users with the capability `bookingextension/examplanning:planall` (managers by default) find the page "Distribute and
book all exams" in the Booking folder of the site administration and in the main navigation. It distributes the
participants of all planned options in one calendar, so no examiner or clerk is planned twice, all or nothing:

- "Try" only checks whether every open participant can be planned.
- "Distribute" saves the distribution as draft plans of the options; the trainers can still change them on the exam
  planning page of their option. Afterwards "Check current distribution" keeps their changes and adds new
  participants, "Distribute anew" starts over and asks first when trainers have changed something.
- "Book" books the saved distribution, only when every exam can still be booked.
- "Enrol the clerks in the courses" enrols the clerks as non-editing teachers in the courses of their exams and keeps
  the enrolments up to date; clerks see their exams read only on the exam planning page ("My protocols").

The runs are done in the background; the page shows the state and the report of the newest run, the current
distribution and the clerks who may not have looked at their calendar.

## Capabilities

- `bookingextension/examplanning:plan`: plan the exams of a booking option (in addition to the trainers of the option).
- `bookingextension/examplanning:planall`: distribute and book the exams of all booking options (managers by default).

## Booking rules

The rule condition "Clerk of the exam" addresses the clerks of the booked exams of an option. When the rule reacts on
an event about a participant, only the clerk of that participant is addressed.

### Mail about a booked exam

The placeholder `{examclerk}` is the name of the clerk of the exam. In a rule on an event it is the clerk of the
participant the event is about, also in the mail to the examiner or to the clerk. Without a clerk it is empty.

Create one rule per recipient, each reacting on the event "Booking slot booked":

| Recipient | Condition |
|-----------|-----------|
| Participant | Select user from event, "User affected by the event" |
| Examiner | Select teachers of a booking option |
| Clerk | Clerk of the exam |

Example text: `{firstnamerelated} {lastnamerelated}: {slotsbooked}, examiner {teacher}, clerk {examclerk}`. Use
`{firstnamerelated}` and `{lastnamerelated}` for the participant, as `{firstname}` is the recipient of the mail.
The examiner gets one mail per participant.

## Requirements

- mod_booking 2026112000 or newer (booking restriction hook `bookingrestriction_interface`, condition
  `extensionrestriction`)
- local_wunderbyte_table 2026112000 or newer
- local_entities 2026120300 or newer (persons, pools, unavailability, planning period and daily limit; managers set
  the planning period and the daily limit on its page "Planning")

## Installation

Copy the folder to `mod/booking/bookingextension/examplanning` and run the Moodle upgrade. Activate it in
Site administration → Plugins → Activity modules → Booking → Exam planning by the trainer.

## License

GNU GPL v3 or later, see `LICENSE`.
