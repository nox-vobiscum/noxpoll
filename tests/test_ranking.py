"""The ranking rule exists in PHP (server render) and JavaScript (live preview); both must agree."""
import json
import random
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

PHP = r"""
require getcwd().'/src/store.php';
$out = [];
foreach (json_decode(stream_get_contents(STDIN), true) as $case) {
    $result = rank_dates($case['poll'], $case['required']);
    $out[] = [array_column($result['ranked'], 'date'), $result['winners']];
}
echo json_encode($out);
"""

JS = r"""
const { rankDates } = require('./public/assets/rank.js');
const cases = JSON.parse(require('fs').readFileSync(0, 'utf8'));
process.stdout.write(JSON.stringify(cases.map(({ poll, required }) => {
  const settings = { onlineDays: poll.onlineDays || [], allowOnline: poll.allowOnline === true,
    preferOnsite: poll.allowOnline === true && poll.preferOnsite === true };
  const result = rankDates(poll.dates, poll.voters, settings, required);
  return [result.ranked.map(day => day.date), result.winners];
})));
"""


def run(command, cases):
    done = subprocess.run(command, input=json.dumps(cases), capture_output=True, text=True, cwd=ROOT, check=True)
    return json.loads(done.stdout)


def case(dates, voters, required=(), **settings):
    return {"poll": {"dates": dates, "voters": voters, **settings}, "required": list(required)}


def voter(name, *choices, dates, online=()):
    return {"name": name, "votes": {d: c for d, c in zip(dates, choices) if c}, "online": [dates[i] for i in online]}


D = ["2030-01-01", "2030-01-02", "2030-01-03"]


class RankingTests(unittest.TestCase):
    def check(self, cases, winners):
        php = run(["php", "-r", PHP], cases)
        js = run(["node", "-e", JS], cases)
        self.assertEqual(php, js)
        self.assertEqual([result[1] for result in php], winners)

    def test_rules(self):
        two = D[:2]
        self.check([
            # fewest "No" beats more "Yes"
            case(two, [voter("a", "yes", "maybe", dates=two), voter("b", "no", "maybe", dates=two)]),
            # required people come first
            case(two, [voter("a", "no", "yes", dates=two), voter("b", "yes", "no", dates=two),
                       voter("c", "yes", "no", dates=two)], required=[0]),
            # without preference online counts as yes, on site breaks the tie
            case(two, [voter("a", "yes", "yes", dates=two, online=[0]), voter("b", "yes", "yes", dates=two)],
                 allowOnline=True),
            # preferred on site: two online weigh like one "No", then fewer real "No" wins
            case(two, [voter("a", "yes", "yes", dates=two, online=[0]), voter("b", "yes", "yes", dates=two, online=[0]),
                       voter("c", "yes", "no", dates=two)], allowOnline=True, preferOnsite=True),
            # equal dates are all named
            case(two, [voter("a", "yes", "yes", dates=two)]),
            # an open answer is not a "No"
            case(two, [voter("a", "yes", "", dates=two)]),
        ], [[D[1]], [D[1]], [D[1]], [D[0]], two, [D[0]]])

    def test_online_only_day(self):
        two = D[:2]
        everyone = [voter("a", "yes", "yes", dates=two, online=[0]), voter("b", "yes", "yes", dates=two)]
        missing = [voter("a", "no", "yes", dates=two), voter("b", "yes", "yes", dates=two)]
        settings = {"allowOnline": True, "preferOnsite": True, "onlineDays": [D[1]]}
        self.check([case(two, everyone, **settings), case(two, missing, **settings),
                    case(two, everyone, onlineDays=[D[1]])], [[D[0]], [D[1]], [D[0]]])

    def test_open_answers_do_not_count_as_attending(self):
        two = D[:2]
        settings = {"allowOnline": True, "preferOnsite": True, "onlineDays": [D[1]]}
        fewer_on_site = [voter("a", "yes", "yes", dates=two, online=[0]), voter("b", "yes", "yes", dates=two, online=[0]),
                         voter("c", "", "yes", dates=two)]
        equal = [voter("a", "yes", "yes", dates=two, online=[0]), voter("b", "yes", "yes", dates=two, online=[0]),
                 voter("c", "", "", dates=two)]
        self.check([case(two, fewer_on_site, **settings), case(two, equal, **settings)], [[D[1]], [D[0]]])

    def test_random_parity(self):
        generator = random.Random(1)
        cases = []
        for _ in range(400):
            dates = [f"2030-02-{day:02d}" for day in range(1, generator.randint(2, 7))]
            voters = []
            for index in range(generator.randint(0, 9)):
                voters.append(voter(f"v{index}", *(generator.choice(["yes", "maybe", "no", ""]) for _ in dates), dates=dates,
                                    online=[i for i in range(len(dates)) if generator.random() < .3]))
            cases.append(case(dates, voters, required=[i for i in range(len(voters)) if generator.random() < .15],
                              allowOnline=generator.random() < .7, preferOnsite=generator.random() < .5,
                              onlineDays=[d for d in dates if generator.random() < .25]))
        self.assertEqual(run(["php", "-r", PHP], cases), run(["node", "-e", JS], cases))


if __name__ == "__main__":
    unittest.main()
