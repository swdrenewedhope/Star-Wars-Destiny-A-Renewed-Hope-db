<?php

namespace AppBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\Controller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;

class UserController extends Controller
{
    public function publicProfileAction ($user_id, $user_name, $page, Request $request)
    {
        $response = new Response();
        $response->setPublic();
        $response->setMaxAge($this->container->getParameter('cache_expiration'));

        $em = $this->getDoctrine()->getManager();
        $user = $em->getRepository('AppBundle:User')->find($user_id);

        if (! $user)
            throw new NotFoundHttpException("No such user.");

        return $this->render('AppBundle:User:profile_public.html.twig', array(
                'user'=> $user
        ));
    }

    public function editProfileAction()
    {
    	$user = $this->getUser();

    	$factions = $this->getDoctrine()->getRepository('AppBundle:Faction')->findAllAndOrderByName();

    	return $this->render('AppBundle:User:profile_edit.html.twig', array(
			'user'=> $user,
            'factions' => $factions
        ));
    }

    public function saveProfileAction(Request $request)
    {
    	$user = $this->getUser();
    	$request = $request;
    	$em = $this->getDoctrine()->getManager();

    	$username = filter_var($request->get('username'), FILTER_SANITIZE_STRING);
    	if($username !== $user->getUsername()) {
    	    $user_existing = $em->getRepository('AppBundle:User')->findOneBy(array('username' => $username));

    	    if($user_existing) {

    	        $this->get('session')
    	        ->getFlashBag()
    	        ->set('error', $this->get("translator")->trans("profile.edit.errors.user_exists", array("%username%" => $username)));

    	        return $this->redirect($this->generateUrl('user_profile_edit'));
    	    }

    	    $user->setUsername($username);
    	}

    	$email = filter_var($request->get('email'), FILTER_SANITIZE_STRING);
    	if($email !== $user->getEmail()) {
    	    $user->setEmail($email);
    	}

    	$resume = filter_var($request->get('resume'), FILTER_SANITIZE_STRING);
    	$affiliation_code = filter_var($request->get('user_affiliation_code'), FILTER_SANITIZE_STRING);
        $notifLocale = filter_var($request->get('notif_locale'), FILTER_SANITIZE_STRING);
    	$notifAuthor = $request->get('notif_author') ? TRUE : FALSE;
    	$notifCommenter = $request->get('notif_commenter') ? TRUE : FALSE;
    	$notifMention = $request->get('notif_mention') ? TRUE : FALSE;
    	$shareDecks = $request->get('share_decks') ? TRUE : FALSE;

    	$user->setColor($affiliation_code);
    	$user->setResume($resume);
        $user->setNotificationLocale($notifLocale);
    	$user->setIsNotifAuthor($notifAuthor);
    	$user->setIsNotifCommenter($notifCommenter);
    	$user->setIsNotifMention($notifMention);
    	$user->setIsShareDecks($shareDecks);

    	$this->getDoctrine()->getManager()->flush();

        $this->get('session')
            ->getFlashBag()
            ->set('notice', $this->get("translator")->trans("profile.edit.success"));

    	return $this->redirect($this->generateUrl('user_profile_edit'));
    }

    public function deleteAccountAction(Request $request)
    {
        $user = $this->getUser();

        if (!$this->get('security.password_encoder')->isPasswordValid($user, (string) $request->get('password'))) {
            $this->get('session')
                ->getFlashBag()
                ->set('error', $this->get("translator")->trans("profile.edit.delete.errors.password"));

            return $this->redirect($this->generateUrl('user_profile_edit'));
        }

        $this->get('accounts')->delete($user);
        $this->get('security.token_storage')->setToken(null);
        $request->getSession()->invalidate();

        return $this->redirect($this->generateUrl('index'));
    }

    public function infoAction(Request $request)
    {
        $jsonp = $request->query->get('jsonp');

        $decklist_id = $request->query->get('decklist_id');
        $card_id = $request->query->get('card_id');

        $content = null;

        $securityContext = $this->container->get('security.context');
        if ($securityContext->isGranted('IS_AUTHENTICATED_REMEMBERED')) 
        {
        	$user = $this->getUser();
        	$user_id = $user->getId();

            $public_profile_url = $this->get('router')->generate('user_profile_public', array(
                    'user_id' => $user_id,
                    'user_name' => urlencode($user->getUsername())
            ));
            $content = array(
                    'public_profile_url' => $public_profile_url,
                    'id' => $user_id,
                    'name' => $user->getUsername(),
                    'affiliation' => $user->getColor(),
                    'donation' => $user->getDonation(),
            );

            if(isset($decklist_id)) {
                $em = $this->getDoctrine()->getManager();
                $decklist = $em->getRepository('AppBundle:Decklist')->find($decklist_id);

				if ($decklist) {
    				$decklist_id = $decklist->getId();

    				$dbh = $this->getDoctrine()->getConnection();

    			    $content['is_liked'] = (boolean) $dbh->executeQuery("SELECT
        				count(*)
        				from decklist d
        				join vote v on v.decklist_id=d.id
        				where v.user_id=?
        				and d.id=?", array($user_id, $decklist_id))->fetch(\PDO::FETCH_NUM)[0];

    			    $content['is_favorite'] = (boolean) $dbh->executeQuery("SELECT
        				count(*)
        				from decklist d
        				join favorite f on f.decklist_id=d.id
        				where f.user_id=?
        				and d.id=?", array($user_id, $decklist_id))->fetch(\PDO::FETCH_NUM)[0];

    			    $content['is_author'] = ($user_id == $decklist->getUser()->getId());

    			    $content['can_delete'] = ($decklist->getNbcomments() == 0) && ($decklist->getNbfavorites() == 0) && ($decklist->getnbVotes() == 0);
				}
            }

            if(isset($card_id)) {
                $em = $this->getDoctrine()->getManager();
                $card = $em->getRepository('AppBundle:Card')->find($card_id);

                if($card) {
                    $reviews = $card->getReviews();
                    foreach($reviews as $review) {
                        if($review->getUser()->getId() === $user->getId()) {
                            $content['review_id'] = $review->getId();
                            $content['review_text'] = $review->getTextMd();
                        }
                    }
                }
            }
        }
        $content = json_encode($content);

        $response = new Response();
        $response->setPrivate();
        if(isset($jsonp))
        {
            $content = "$jsonp($content)";
            $response->headers->set('Content-Type', 'application/javascript');
        } else
        {
            $response->headers->set('Content-Type', 'application/json');
        }
        $response->setContent($content);

        return $response;

    }

    public function remindAction($username)
    {
    	$user = $this->get('fos_user.user_manager')->findUserByUsername($username);
    	if(!$user) {
    		throw new NotFoundHttpException("Cannot find user from username [$username]");
    	}
    	if(!$user->getConfirmationToken()) {
    		return $this->render('AppBundle:User:remind-no-token.html.twig');
    	}

    	$this->get('fos_user.mailer')->sendConfirmationEmailMessage($user);

    	$this->get('session')->set('fos_user_send_confirmation_email/email', $user->getEmail());

    	$url = $this->get('router')->generate('fos_user_registration_check_email');
    	return $this->redirect($url);
    }

}
