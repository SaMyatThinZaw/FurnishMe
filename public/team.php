<?php
require_once __DIR__ . '/../app/bootstrap.php';

// Illustrative profiles do not represent staff or contributors.
$teamProfiles = [
    [
        'member_id' => '01',
        'display_name' => 'Avery Morgan',
        'role' => 'Project Lead & Business Analyst',
        'biography' => 'I enjoy turning broad ideas into clear priorities. I focus on understanding what shoppers need and helping each part of a project work toward the same goal.',
        'ambition' => 'To make everyday shopping feel simple, thoughtful, and well organised.',
        'interests' => ['Product Discovery', 'Clear Communication'],
        'image' => 'static/team/portraits/01-avery-morgan.webp',
    ],
    [
        'member_id' => '02',
        'display_name' => 'Jordan Blake',
        'role' => 'UI/UX Designer',
        'biography' => 'I care about the small choices that make an interface feel welcoming. Colour, typography, and clear navigation are how I turn complicated journeys into comfortable experiences.',
        'ambition' => 'To design interfaces people can understand without needing instructions.',
        'interests' => ['Visual Design', 'Usability'],
        'image' => 'static/team/portraits/02-jordan-blake.webp',
    ],
    [
        'member_id' => '03',
        'display_name' => 'Kenji Sato',
        'role' => 'Frontend Developer',
        'biography' => 'I enjoy bringing designs to life through clean, responsive interfaces. My favourite details are useful interactions, clear feedback, and layouts that work comfortably across different screens.',
        'ambition' => 'To build accessible interfaces that feel natural on every device.',
        'interests' => ['Responsive Interfaces', 'Accessibility'],
        'image' => 'static/team/portraits/03-kenji-sato.webp',
    ],
    [
        'member_id' => '04',
        'display_name' => 'Aisha Rahman',
        'role' => 'Backend & Database Engineer',
        'biography' => 'I like the logic behind a dependable application. I focus on organising data, validating requests, and making sure the system behaves consistently when different parts work together.',
        'ambition' => 'To build reliable systems that protect data and earn users’ trust.',
        'interests' => ['Data Modelling', 'Reliable Workflows'],
        'image' => 'static/team/portraits/04-aisha-rahman.webp',
    ],
    [
        'member_id' => '05',
        'display_name' => 'Nia Okafor',
        'role' => 'DevOps & Deployment Engineer',
        'biography' => 'I enjoy making projects easier to run and maintain. Repeatable setup steps, practical automation, and clear troubleshooting notes help turn a working idea into a dependable application.',
        'ambition' => 'To make deployment predictable and maintenance less stressful.',
        'interests' => ['Automation', 'Deployment'],
        'image' => 'static/team/portraits/05-nia-okafor.webp',
    ],
    [
        'member_id' => '06',
        'display_name' => 'Omar Haddad',
        'role' => 'Operations & Sales Coordinator',
        'biography' => 'I enjoy understanding what people need before suggesting a next step. Clear product information and thoughtful customer conversations help make the shopping experience more approachable.',
        'ambition' => 'To make every enquiry feel heard and every next step clear.',
        'interests' => ['Customer Experience', 'Product Knowledge'],
        'image' => 'static/team/portraits/06-omar-haddad.webp',
    ],
];

function team_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team | FurnishMe</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body class="team-page storefront-page">

    <?php include(__DIR__ . '/../components/header.php'); ?>


    <?php include(__DIR__ . '/../components/navbar.php'); ?>



    <main class="team-main storefront-main">
        <section class="storefront-page-header" aria-labelledby="team-page-title">
            <h1 class="storefront-page-title" id="team-page-title">Meet the FurnishMe Team</h1>
            <p class="storefront-page-description">These profiles are illustrative, and their portraits are AI-generated. They do not represent employees or contributors.</p>
        </section>

        <section class="team-profiles" aria-label="Illustrative team profiles">
            <div class="team-profile-grid">
                <?php foreach ($teamProfiles as $profile): ?>
                    <?php
                    $photoPath = __DIR__ . '/' . $profile['image'];
                    $photoSize = is_file($photoPath) ? getimagesize($photoPath) : false;
                    ?>
                    <article class="team-profile-card team-profile-<?= team_e($profile['member_id']) ?>" aria-labelledby="team-name-<?= team_e($profile['member_id']) ?>">
                        <div class="team-profile-photo">
                            <?php if ($photoSize !== false): ?>
                                <img
                                    src="<?= team_e(app_url($profile['image'])) ?>"
                                    alt="AI-generated portrait of fictional team member <?= team_e($profile['display_name']) ?>."
                                    width="<?= (int) $photoSize[0] ?>"
                                    height="<?= (int) $photoSize[1] ?>"
                                    loading="<?= $profile['member_id'] === '01' ? 'eager' : 'lazy' ?>"
                                    decoding="async">
                            <?php else: ?>
                                <span class="team-profile-photo-fallback" aria-hidden="true"></span>
                            <?php endif; ?>
                        </div>
                        <div class="team-profile-body">
                            <h2 class="team-profile-name" id="team-name-<?= team_e($profile['member_id']) ?>"><?= team_e($profile['display_name']) ?></h2>
                            <p class="team-profile-role"><?= team_e($profile['role']) ?></p>
                            <p class="team-profile-bio"><?= team_e($profile['biography']) ?></p>
                            <div class="team-profile-ambition">
                                <h3>Ambition</h3>
                                <p><?= team_e($profile['ambition']) ?></p>
                            </div>
                            <div class="team-profile-interests">
                                <h3>Focus areas</h3>
                                <div class="team-profile-skills">
                                    <?php foreach ($profile['interests'] as $interest): ?>
                                        <span><?= team_e($interest) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

    </main>







    <?php include(__DIR__ . '/../components/footer.php'); ?>

    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
