<?php
/**
 * Usmani Cricket Academy: registration form handler.
 *
 * Takes the fields of the academy's paper registration form (see the Register
 * section of index.html). Every registration is appended to
 * data/registrations.csv and the optional player photo is saved in data/photos/
 * (both blocked from the web by data/.htaccess). If the server can send mail,
 * the registration is also emailed to REGISTRATION_TO with the photo attached.
 * Responds with JSON for fetch() requests and redirects back for plain posts.
 */

// Inbox that receives registrations.
const REGISTRATION_TO   = 'usmanicricketacademy@gmail.com';
// Sender must be an address on your own domain or many hosts reject the mail.
const REGISTRATION_FROM = 'no-reply@usmanicricket.com';

const BRANCHES = [
    'dolphin'  => 'UCA Dolphin - Precinct 02 (Mon, Tue, Wed)',
    'diamond'  => 'UCA Diamond - Precinct 12 (Thu, Fri, Sat)',
    'platinum' => 'UCA Platinum - Precinct 12 (Mon, Tue, Wed)',
];
const GENDERS  = ['Male', 'Female'];
const SIZES    = ['S', 'M', 'L'];
const PHOTO_MAX_BYTES = 3 * 1024 * 1024;

$wantsJson = isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;

function respond($ok, $message, $code = 200)
{
    global $wantsJson;
    if ($wantsJson) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message]);
    } else {
        header('Location: index.html' . ($ok ? '?registered=1' : '') . '#register', true, 303);
    }
    exit;
}

function field($name, $max = 200)
{
    $v = isset($_POST[$name]) ? trim((string) $_POST[$name]) : '';
    $v = preg_replace('/[\r\n\t]+/', ' ', $v);          // no header injection / CSV breaks
    return mb_substr($v, 0, $max, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Method not allowed.', 405);
}

// Honeypot: bots fill every field. Pretend success.
if (field('website') !== '') {
    respond(true, 'Thank you!');
}

$data = [
    'full_name'   => field('full_name', 80),
    'father_name' => field('father_name', 80),
    'dob'         => field('dob', 10),
    'age'         => '',
    'contact'     => field('contact', 20),
    'address'     => field('address', 160),
    'gender'      => field('gender', 10),
    'uniform'     => field('uniform', 2),
    'branch'      => field('branch', 20),
    'fee_registration' => field('fee_registration', 30),
    'fee_monthly'      => field('fee_monthly', 30),
    'price_uniform'    => field('price_uniform', 30),
    'price_upper'      => field('price_upper', 30),
    'price_cap'        => field('price_cap', 30),
    'ack_guardian'     => field('ack_guardian', 80),
    'ack_child'        => field('ack_child', 80),
    'signature'        => field('signature', 80),
    'photo'       => '',
];

$errors = [];
if ($data['full_name'] === '')   $errors[] = 'full name';
if ($data['father_name'] === '') $errors[] = "father's name";

$dob = DateTime::createFromFormat('!Y-m-d', $data['dob']);
if (!$dob || $dob->format('Y-m-d') !== $data['dob']) {
    $errors[] = 'date of birth';
} else {
    $age = $dob->diff(new DateTime('today'))->y;
    if ($dob > new DateTime('today') || $age < 3 || $age > 70) {
        $errors[] = 'date of birth';
    }
    $data['age'] = (string) $age;
}
if (!preg_match('/^[+\d][\d\s-]{9,18}$/', $data['contact']))  $errors[] = 'contact no.';
if ($data['address'] === '')                                   $errors[] = 'address';
if (!in_array($data['gender'], GENDERS, true))                 $errors[] = 'gender';
if (!in_array($data['uniform'], SIZES, true))                  $errors[] = 'uniform size';
if (!isset(BRANCHES[$data['branch']]))                         $errors[] = 'branch';
if ($data['ack_guardian'] === '' || $data['ack_child'] === '') $errors[] = 'acknowledgement names';
if ($data['signature'] === '')                                 $errors[] = 'signature';
if (field('agree') !== '1')                                    $errors[] = 'agreement';

if ($errors) {
    respond(false, 'Please check: ' . implode(', ', $errors) . '.', 422);
}
$data['branch'] = BRANCHES[$data['branch']];

/* ---------- Photo (optional) ---------- */
$dir = __DIR__ . '/data';
if (!is_dir($dir)) {
    @mkdir($dir, 0750, true);
}
$photoPath = '';
$photoMime = '';
if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK
    && $_FILES['photo']['size'] > 0 && $_FILES['photo']['size'] <= PHOTO_MAX_BYTES) {
    $info = @getimagesize($_FILES['photo']['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if ($info && isset($types[$info[2]])) {
        $photoDir = $dir . '/photos';
        if (!is_dir($photoDir)) {
            @mkdir($photoDir, 0750, true);
        }
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($data['full_name'])), '-');
        $name = date('Ymd-His') . '-' . ($slug !== '' ? substr($slug, 0, 40) : 'player') . '-' . bin2hex(random_bytes(3)) . '.' . $types[$info[2]];
        if (@move_uploaded_file($_FILES['photo']['tmp_name'], $photoDir . '/' . $name)) {
            $photoPath = $photoDir . '/' . $name;
            $photoMime = $info['mime'];
            $data['photo'] = 'photos/' . $name;
        }
    }
}

/* ---------- Save to CSV ---------- */
$file = $dir . '/registrations.csv';
$header = array_merge(['date'], array_keys($data), ['ip']);
// a file started by an older version of the form has other columns: keep it aside
if (file_exists($file) && ($old = @fopen($file, 'r'))) {
    $first = fgetcsv($old);
    fclose($old);
    if ($first !== $header) {
        @rename($file, $dir . '/registrations-before-' . date('Ymd-His') . '.csv');
    }
}
$isNew = !file_exists($file);
$saved = false;
if ($fh = @fopen($file, 'a')) {
    if (flock($fh, LOCK_EX)) {
        if ($isNew) {
            fputcsv($fh, $header);
        }
        // Leading = + - @ would be run as formulas when opened in Excel
        $row = array_map(function ($v) {
            return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
        }, array_values($data));
        array_unshift($row, date('Y-m-d H:i:s'));
        $row[] = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        $saved = fputcsv($fh, $row) !== false;
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

/* ---------- Email ---------- */
$text = "New registration - Usmani Cricket Academy\n\n"
      . "Full name:     {$data['full_name']}\n"
      . "Father's name: {$data['father_name']}\n"
      . "D.O.B.:        {$data['dob']} (age {$data['age']})\n"
      . "Contact no.:   {$data['contact']}\n"
      . "Address:       {$data['address']}\n"
      . "Gender:        {$data['gender']}\n"
      . "Uniform size:  {$data['uniform']}\n"
      . "Branch:        {$data['branch']}\n"
      . "Photo:         " . ($data['photo'] !== '' ? 'attached (saved as data/' . $data['photo'] . ')' : 'none') . "\n\n"
      . "Joining process\n"
      . "a) Registration fee: {$data['fee_registration']}\n"
      . "b) Uniform price:    {$data['price_uniform']}\n"
      . "c) Monthly fee:      {$data['fee_monthly']}\n"
      . "d) Upper price:      {$data['price_upper']}\n"
      . "e) Cap price:        {$data['price_cap']}\n\n"
      . "Acknowledgement: I {$data['ack_guardian']}, father / guardian of {$data['ack_child']}, agree to all rules,\n"
      . "regulations and policies of Usmani Cricket Academy (box ticked).\n"
      . "Signed (typed): {$data['signature']}  on " . date('d/m/Y') . "\n";

$subject = 'New registration: ' . $data['full_name'] . ' (' . $data['branch'] . ')';
$headers = 'From: Usmani Cricket Academy <' . REGISTRATION_FROM . ">\r\nMIME-Version: 1.0\r\n";

if ($photoPath !== '') {
    $b = 'uca-' . bin2hex(random_bytes(8));
    $headers .= "Content-Type: multipart/mixed; boundary=\"$b\"\r\n";
    $ext = pathinfo($photoPath, PATHINFO_EXTENSION);
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
          . str_replace("\n", "\r\n", $text) . "\r\n"
          . "--$b\r\nContent-Type: $photoMime; name=\"player-photo.$ext\"\r\n"
          . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"player-photo.$ext\"\r\n\r\n"
          . chunk_split(base64_encode(file_get_contents($photoPath))) . "--$b--\r\n";
} else {
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body = $text;
}
$mailed = @mail(REGISTRATION_TO, $subject, $body, $headers);

if (!$saved && !$mailed) {
    respond(false, 'Could not save your registration. Please call +92 300 938 2539.', 500);
}

respond(true, 'Thank you! ' . $data['full_name'] . ' is registered. We will call you shortly to confirm.');
