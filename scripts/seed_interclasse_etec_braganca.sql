-- Execute com psql -X -v ON_ERROR_STOP=1 --single-transaction -f deste arquivo.
ALTER TABLE public.events ALTER COLUMN start_date DROP NOT NULL;

CREATE TEMP TABLE etec_schedule (
    modality text NOT NULL,
    sort_order integer PRIMARY KEY,
    gender text NOT NULL,
    group_name text NOT NULL,
    home_class text NOT NULL,
    away_class text NOT NULL
) ON COMMIT DROP;

INSERT INTO etec_schedule VALUES
    ('basquete', 1,  'feminino',  'A', '1LOG', '2ADM'),
    ('basquete', 2,  'masculino', 'A', '2RH',  '3DS'),
    ('basquete', 3,  'feminino',  'A', '1LOG', '1RH'),
    ('basquete', 4,  'masculino', 'A', '2DS',  '3DS'),
    ('basquete', 5,  'feminino',  'A', '2ADM', '1RH'),
    ('basquete', 6,  'masculino', 'A', '2DS',  '2RH'),
    ('basquete', 7,  'masculino', 'B', '1LOG', '1DS'),
    ('basquete', 8,  'masculino', 'B', '1LOG', '2LOG'),
    ('basquete', 9,  'masculino', 'B', '2LOG', '1DS'),
    ('basquete', 10, 'masculino', 'C', '1RH',  '2ADM'),
    ('basquete', 11, 'masculino', 'C', '3ADM', '1ADM'),
    ('basquete', 12, 'masculino', 'C', '1RH',  '1ADM'),
    ('basquete', 13, 'masculino', 'C', '2ADM', '3ADM'),
    ('basquete', 14, 'masculino', 'C', '1RH',  '3ADM'),
    ('basquete', 15, 'masculino', 'C', '2ADM', '1ADM'),
    ('futsal', 19, 'feminino',  'A', '2ADM', '1RH'),
    ('futsal', 20, 'masculino', 'A', '1LOG', '1DS'),
    ('futsal', 21, 'feminino',  'A', '2ADM', '2RH'),
    ('futsal', 22, 'masculino', 'A', '1LOG', '3ADM'),
    ('futsal', 23, 'feminino',  'A', '1RH',  '2RH'),
    ('futsal', 24, 'masculino', 'A', '3ADM', '1DS'),
    ('futsal', 25, 'feminino',  'A', '1LOG', '2RH'),
    ('futsal', 26, 'masculino', 'B', '2ADM', '1RH'),
    ('futsal', 27, 'feminino',  'A', '1LOG', '2ADM'),
    ('futsal', 28, 'masculino', 'B', '1ADM', '1RH'),
    ('futsal', 29, 'feminino',  'A', '1LOG', '1RH'),
    ('futsal', 30, 'masculino', 'B', '1ADM', '2ADM'),
    ('futsal', 31, 'masculino', 'C', '2RH',  '2DS'),
    ('futsal', 32, 'masculino', 'C', '3DS',  '2LOG'),
    ('futsal', 33, 'masculino', 'C', '2DS',  '2LOG'),
    ('futsal', 34, 'masculino', 'C', '2RH',  '3DS'),
    ('futsal', 35, 'masculino', 'C', '2DS',  '3DS'),
    ('futsal', 36, 'masculino', 'C', '2RH',  '2LOG');

DO $seed$
DECLARE
    event_name text := 'Interclasse da ETEC de Bragança Paulista';
    event_id_new integer;
    creator_id integer;
    semifinal1 integer;
    semifinal2 integer;
    sport record;
    inserted_matches integer;
BEGIN
    IF EXISTS (SELECT 1 FROM public.events WHERE name = event_name) THEN
        RAISE EXCEPTION 'Evento já cadastrado: %', event_name;
    END IF;

    SELECT id INTO STRICT creator_id
    FROM public.users
    WHERE role = 'admin'
    ORDER BY id
    LIMIT 1;

    INSERT INTO public.classes (name)
    SELECT '1ADM'
    WHERE NOT EXISTS (SELECT 1 FROM public.classes WHERE name = '1ADM');

    INSERT INTO public.events
        (name, description, created_by, status, group_count, teams_advancing_per_group, advancement_mode)
    VALUES
        (event_name,
         E'Dia 1 — Basquete\nDia 2 — Futsal\n\nFeminino: todas as turmas jogam entre si uma vez.\nMasculino: avançam o 1º dos grupos A e B e os dois primeiros do grupo C.',
         creator_id, 'em_andamento', 3, 0, 'per_group')
    RETURNING id INTO event_id_new;

    FOR sport IN
        SELECT * FROM (VALUES
            ('basquete', 'pontos', 4, 16, '{"quarters":[{"home":0,"away":0},{"home":0,"away":0},{"home":0,"away":0},{"home":0,"away":0}]}'::jsonb),
            ('futsal', 'gols', NULL, 37, '{"home":0,"away":0}'::jsonb)
        ) AS settings(modality, score_type, quarters_count, semifinal_order, score_data)
    LOOP
        INSERT INTO public.event_modalities
            (event_id, modality, score_type, quarters_count, max_players_per_team, bracket_type)
        VALUES
            (event_id_new, sport.modality, sport.score_type, sport.quarters_count, 10, 'groups');

        INSERT INTO public.event_group_advancement (event_id, modality, gender, group_name, teams_advancing)
        VALUES (event_id_new, sport.modality, 'masculino', 'A', 1),
               (event_id_new, sport.modality, 'masculino', 'B', 1),
               (event_id_new, sport.modality, 'masculino', 'C', 2),
               (event_id_new, sport.modality, 'feminino', 'A', 0);

        INSERT INTO public.teams (event_id, modality, gender, group_name, name, class_name)
        SELECT DISTINCT event_id_new, sport.modality, s.gender, s.group_name,
            left(c.name, 1) || 'º ' || CASE substring(c.name FROM 2)
                WHEN 'DS' THEN 'D.S'
                WHEN 'RH' THEN 'R.H'
                WHEN 'LOG' THEN 'Log'
                ELSE substring(c.name FROM 2)
            END,
            c.name
        FROM etec_schedule s
        JOIN public.classes c ON c.name IN (s.home_class, s.away_class) AND c.archived_at IS NULL
        WHERE s.modality = sport.modality;

        INSERT INTO public.matches
            (event_id, modality, gender, stage, group_name, home_team_id, away_team_id, score_data, sort_order)
        SELECT event_id_new, s.modality, s.gender, 'grupo', s.group_name, h.id, a.id, sport.score_data, s.sort_order
        FROM etec_schedule s
        JOIN public.teams h ON (h.event_id, h.modality, h.gender, h.group_name, h.class_name)
            = (event_id_new, s.modality, s.gender, s.group_name, s.home_class)
        JOIN public.teams a ON (a.event_id, a.modality, a.gender, a.group_name, a.class_name)
            = (event_id_new, s.modality, s.gender, s.group_name, s.away_class)
        WHERE s.modality = sport.modality
        ORDER BY s.sort_order;

        GET DIAGNOSTICS inserted_matches = ROW_COUNT;
        IF inserted_matches <> (SELECT count(*) FROM etec_schedule WHERE modality = sport.modality) THEN
            RAISE EXCEPTION 'Falha ao cadastrar os confrontos de %', sport.modality;
        END IF;

        INSERT INTO public.matches (event_id, modality, gender, stage, score_data, sort_order, qualification_sources)
        VALUES (event_id_new, sport.modality, 'masculino', 'semifinal', sport.score_data, sport.semifinal_order,
                '{"home":{"type":"group_rank","group":"A","position":1},"away":{"type":"group_rank","group":"C","position":2}}')
        RETURNING id INTO semifinal1;

        INSERT INTO public.matches (event_id, modality, gender, stage, score_data, sort_order, qualification_sources)
        VALUES (event_id_new, sport.modality, 'masculino', 'semifinal', sport.score_data, sport.semifinal_order + 1,
                '{"home":{"type":"group_rank","group":"B","position":1},"away":{"type":"group_rank","group":"C","position":1}}')
        RETURNING id INTO semifinal2;

        INSERT INTO public.matches (event_id, modality, gender, stage, score_data, sort_order, home_source_match_id, away_source_match_id)
        VALUES (event_id_new, sport.modality, 'masculino', 'final', sport.score_data, sport.semifinal_order + 2, semifinal1, semifinal2);
    END LOOP;

    RAISE NOTICE 'Evento cadastrado com ID %', event_id_new;
END
$seed$;
